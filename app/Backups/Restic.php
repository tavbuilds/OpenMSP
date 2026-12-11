<?php

namespace App\Backups;

use App\Models\BackupSite;
use Illuminate\Contracts\Process\ProcessResult;

/**
 * One site's restic repository on the Storage Box.
 *
 * restic talks to the box through rclone ("rclone:box:<prefix>/<slug>"),
 * so the box login lives only in environment variables, exactly like the
 * customer's SFTP login. restic encrypts everything with AES-256 before it
 * leaves this server; the box only ever sees ciphertext.
 */
class Restic
{
    public const REMOTE = 'box';

    private ?Scratch $scratch = null;

    /** @var array<string, string> */
    private array $env = [];

    public function __construct(
        public readonly BackupSite $site,
        public readonly Shell $shell,
    ) {}

    public function open(): static
    {
        if ($this->scratch !== null) {
            return $this;
        }

        $target = SftpTarget::forStorageBox();
        if (! filled($target->hostKey)) {
            throw new BackupException(__('The Storage Box host key is not known yet. Test the connection under Backup storage first.'));
        }

        $this->shell->hide([...$target->secrets(), $this->site->repository_password, BackupSettings::recoveryPassword()]);
        $this->scratch = Scratch::make();
        $this->env = [
            ...$target->rcloneEnv(self::REMOTE, $this->scratch, $this->shell),
            'RESTIC_REPOSITORY' => 'rclone:'.self::REMOTE.':'.$this->site->repositoryPath(),
            'RESTIC_PASSWORD' => (string) $this->site->repository_password,
            'RESTIC_PROGRESS_FPS' => '0.016',
        ];

        return $this;
    }

    public function close(): void
    {
        $this->scratch?->remove();
        $this->scratch = null;
        $this->env = [];
    }

    /**
     * @param  list<string>  $args
     */
    public function run(array $args, ?string $cwd = null, int $timeout = 6 * 3600, ?string $input = null): ProcessResult
    {
        $this->open();

        return $this->shell->run(['restic', ...$args], $this->env, $cwd, $input, $timeout);
    }

    /**
     * @param  list<string>  $args
     */
    public function mustRun(array $args, string $what, ?string $cwd = null, int $timeout = 6 * 3600): ProcessResult
    {
        $result = $this->run($args, $cwd, $timeout);
        if (! $result->successful()) {
            throw new BackupException($what.': '.$this->shell->explain($result));
        }

        return $result;
    }

    /**
     * Create the repository on first use and add the recovery password as
     * a second key, so the operator can open it without OpenMSP.
     */
    public function ensureRepository(): void
    {
        if ($this->site->repository_initialised_at !== null) {
            return;
        }

        $exists = $this->run(['cat', 'config'], timeout: 300);
        if (! $exists->successful()) {
            $this->mustRun(['init'], 'Creating the repository', timeout: 300);

            $file = $this->scratch->write('recovery', BackupSettings::recoveryPassword());
            $this->mustRun(['key', 'add', '--new-password-file', $file, '--host', 'openmsp-recovery'], 'Adding the recovery key', timeout: 300);
            @unlink($file);
        }

        $this->site->forceFill(['repository_initialised_at' => now()])->saveQuietly();
    }

    /**
     * @param  list<string>  $paths  relative to $cwd
     * @param  list<string>  $tags
     * @return array{snapshot_id: string, data_added: int, files: int, bytes: int, unreadable: list<string>}
     */
    public function backup(string $cwd, array $paths, array $tags): array
    {
        $args = ['backup', '--json', '--host', $this->site->slug, '--exclude-caches'];
        foreach ($tags as $tag) {
            $args[] = '--tag';
            $args[] = $tag;
        }

        $result = $this->run([...$args, ...$paths], $cwd);

        // Exit code 3: the snapshot was saved, but some files could not be
        // read. That snapshot is still the best copy there is, so it counts,
        // with the unreadable files as a warning.
        if (! $result->successful() && $result->exitCode() !== 3) {
            throw new BackupException('Saving the snapshot: '.$this->shell->explain($result));
        }

        $unreadable = [];
        $summary = null;
        foreach (explode("\n", trim($result->output()."\n".$result->errorOutput())) as $line) {
            $data = json_decode($line, true);
            if (! is_array($data)) {
                continue;
            }
            if (($data['message_type'] ?? null) === 'summary') {
                $summary = $data;
            } elseif (($data['message_type'] ?? null) === 'error' && isset($data['item'])) {
                $unreadable[] = (string) $data['item'];
            }
        }

        if ($summary === null || ! isset($summary['snapshot_id'])) {
            throw new BackupException('restic did not report a snapshot: '.$this->shell->explain($result));
        }

        return [
            'snapshot_id' => (string) $summary['snapshot_id'],
            'data_added' => (int) ($summary['data_added'] ?? 0),
            'files' => (int) ($summary['total_files_processed'] ?? 0),
            'bytes' => (int) ($summary['total_bytes_processed'] ?? 0),
            'unreadable' => $unreadable,
        ];
    }

    /**
     * Snapshot ids that still exist.
     *
     * @return list<string>
     */
    public function snapshotIds(): array
    {
        $result = $this->mustRun(['snapshots', '--json'], 'Listing snapshots', timeout: 600);
        $data = json_decode($result->output(), true);

        return is_array($data) ? array_values(array_map(fn (array $s) => (string) $s['id'], $data)) : [];
    }

    /** Remove snapshots past the retention window; the newest always stays. */
    public function applyRetention(int $days): void
    {
        $this->mustRun([
            'forget', '--keep-within', max(1, $days).'d', '--keep-last', '1', '--prune',
        ], 'Removing old snapshots');
    }

    public function forget(string $snapshotId): void
    {
        $this->mustRun(['forget', $snapshotId, '--prune'], 'Removing the snapshot');
    }

    public function restore(string $snapshotId, string $target, ?string $include = null): void
    {
        $args = ['restore', $snapshotId, '--target', $target];
        if ($include !== null) {
            $args[] = '--include';
            $args[] = $include;
        }

        $this->mustRun($args, 'Restoring the snapshot');
    }

    /**
     * Stream a snapshot (or one file of it) to a file on disk; a zip when
     * $path is a folder.
     */
    public function dumpTo(string $snapshotId, string $path, string $targetFile, bool $zip): void
    {
        $this->open();
        $args = ['restic', 'dump'];
        if ($zip) {
            $args[] = '--archive';
            $args[] = 'zip';
        }
        $args[] = $snapshotId;
        $args[] = $path;

        $result = $this->shell->run(
            ['sh', '-c', '"$@" > "$OMSP_OUT"', 'sh', ...$args],
            [...$this->env, 'OMSP_OUT' => $targetFile],
            timeout: 6 * 3600,
        );

        if (! $result->successful()) {
            @unlink($targetFile);
            throw new BackupException('Building the download'.': '.$this->shell->explain($result));
        }
    }

    /** Delete the whole repository folder from the Storage Box. */
    public function destroyRepository(): void
    {
        $this->open();
        $result = $this->shell->run(
            ['rclone', 'purge', self::REMOTE.':'.$this->site->repositoryPath(), '--log-level=ERROR'],
            $this->env,
            timeout: 3600,
        );

        if (! $result->successful() && ! str_contains($result->errorOutput(), 'not found')) {
            throw new BackupException('Deleting the backups from the Storage Box'.': '.$this->shell->explain($result));
        }
    }
}
