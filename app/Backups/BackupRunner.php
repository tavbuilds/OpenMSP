<?php

namespace App\Backups;

use App\Backups\Scan\Inventory;
use App\Backups\Scan\Scanner;
use App\Backups\Scan\WordfenceFeed;
use App\Enums\BackupDatabaseMethod;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\FindingSeverity;
use App\Models\BackupFinding;
use App\Models\BackupRun;
use App\Models\BackupSite;
use App\Models\User;
use App\Notifications\BackupAlert;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * One backup of one site, start to finish:
 *
 *  1. database dump through the agent or SSH          → database.sql.gz
 *  2. md5 list of code files on the server             (catches timestomping)
 *  3. rclone sync of changed files into the local mirror
 *  4. restic snapshot of mirror + dump to the Storage Box
 *  5. retention: snapshots older than the window are forgotten and pruned
 *  6. scan of the mirror, findings, mail when something new is serious
 */
class BackupRunner
{
    public const MIRROR = 'public_html';

    public const DUMP = 'database.sql.gz';

    public const README = 'RESTORE.txt';

    public const MANIFEST = 'openmsp-manifest.json';

    public function __construct(
        private readonly Scanner $scanner,
        private readonly WordfenceFeed $wordfence,
    ) {}

    public static function workDir(BackupSite $site): string
    {
        return BackupSettings::workPath('sites/'.$site->getKey());
    }

    public static function channelFor(SiteConnection $connection): SiteChannel
    {
        return $connection->site->db_method === BackupDatabaseMethod::Ssh
            ? new SshChannel($connection)
            : new AgentChannel($connection);
    }

    public function start(BackupSite $site, BackupTrigger $trigger, ?User $user = null): BackupRun
    {
        $run = $site->runs()->create([
            'trigger' => $trigger,
            'status' => BackupStatus::Queued,
            'user_id' => $user?->getKey(),
        ]);

        return $this->run($run);
    }

    public function run(BackupRun $run): BackupRun
    {
        $site = $run->site;
        $shell = new Shell;
        $connection = new SiteConnection($site, $shell);
        $restic = new Restic($site, $shell);
        $channel = null;
        $warnings = [];

        $work = self::workDir($site);
        $mirror = $work.'/'.self::MIRROR;
        File::ensureDirectoryExists($mirror);

        $run->forceFill(['status' => BackupStatus::Running, 'started_at' => now()]);
        $run->appendLog('Backup started ('.$run->trigger->value.').');
        $run->save();

        try {
            $rules = new ExcludeRules($site->excludePatterns());
            $connection->open();
            $channel = self::channelFor($connection);

            // 1. Database
            $dump = $work.'/'.self::DUMP;
            @unlink($dump);
            $channel->dump($dump);
            $run->database_bytes = (int) filesize($dump);
            $run->appendLog('Database dump: '.self::bytes($run->database_bytes).'.');
            $run->save();

            // 2. What the server says its code files contain
            $remoteHashes = null;
            try {
                $remoteHashes = $channel->hashes($rules);
                $run->appendLog($remoteHashes === null
                    ? 'No hash list from the server; comparing by size and date only.'
                    : 'Hash list: '.count($remoteHashes).' code files.');
            } catch (Throwable $e) {
                $run->appendLog('Hash list failed: '.$shell->redact($e->getMessage()));
            }

            // 3. Files
            $run->appendLog('Downloading changed files…');
            $run->save();
            $filter = $connection->scratch()->write('filter.txt', $rules->rcloneFilter());
            // rclone reports its progress every minute; that goes into the
            // log so a long first download does not look stuck.
            $lastProgress = 0;
            $progress = function (string $type, string $buffer) use ($run, &$lastProgress): void {
                foreach (explode("\n", $buffer) as $line) {
                    $stats = Shell::progressIn($line);
                    if ($stats !== null && time() - $lastProgress >= 50) {
                        $lastProgress = time();
                        $run->appendLog('Downloading: '.$stats);
                        $run->save();
                    }
                }
            };
            $sync = $connection->rclone([
                'sync', $connection->remote(), $mirror,
                '--filter-from', $filter,
                '--delete-excluded',
                '--skip-links',
                '--transfers', '4',
                '--checkers', '8',
                '--retries', '3',
                '--low-level-retries', '10',
                '--stats', '60s',
                '--stats-one-line',
                '--stats-log-level', 'ERROR',
            ], timeout: 6 * 3600, output: $progress);

            if (! $sync->successful()) {
                $message = $shell->explain($sync);
                if (in_array($sync->exitCode(), [3, 7], true) || ! is_file($mirror.'/wp-settings.php')) {
                    throw new BackupException(__('Downloading the files failed: :error', ['error' => $message]));
                }
                $warnings[] = 'Some files could not be downloaded: '.$message;
                $run->appendLog('File download finished with errors: '.$message);
            }

            $previous = Manifest::load($work.'/manifest.json');
            $current = Manifest::build($mirror, $previous);

            if ($remoteHashes !== null) {
                $stale = [];
                foreach ($remoteHashes as $path => $md5) {
                    if ($current->has($path) && $current->md5($path) !== null && $current->md5($path) !== $md5) {
                        $stale[] = $path;
                    }
                }

                if ($stale !== []) {
                    $list = $connection->scratch()->write('stale.txt', implode("\n", $stale)."\n");
                    $fix = $connection->rclone([
                        'copy', $connection->remote(), $mirror,
                        '--files-from', $list, '--ignore-times', '--no-traverse',
                    ], timeout: 3600);
                    $run->appendLog(count($stale).' file(s) changed without a new size or date; downloaded again.');
                    if (! $fix->successful()) {
                        $warnings[] = 'Re-downloading changed files failed: '.$shell->explain($fix);
                    }
                    $current = Manifest::build($mirror, $current);
                }
            }

            $diff = $current->diff($previous);
            $run->files_count = $current->count();
            $run->files_bytes = $current->bytes();
            $run->changed_files = count($diff['added']) + count($diff['changed']) + count($diff['removed']);
            $run->appendLog('Files: '.$current->count().' ('.self::bytes($current->bytes()).'), '.$run->changed_files.' changed.');

            $inventory = Inventory::read($mirror);
            $run->inventory = $inventory;
            $run->save();

            // 4. Snapshot
            file_put_contents($work.'/'.self::README, $this->readme($site, $run, $inventory));
            file_put_contents($work.'/'.self::MANIFEST, json_encode([
                'site' => $site->name,
                'url' => $site->url,
                'created_at' => now()->toIso8601String(),
                'trigger' => $run->trigger->value,
                'inventory' => $inventory,
                'files' => $current->count(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            $restic->ensureRepository();
            $snapshot = $restic->backup($work, [self::MIRROR, self::DUMP, self::README, self::MANIFEST], ['openmsp', $run->trigger->value]);
            $run->snapshot_id = $snapshot['snapshot_id'];
            $run->bytes_added = $snapshot['data_added'];
            $run->appendLog('Snapshot '.substr($snapshot['snapshot_id'], 0, 8).' saved, '.self::bytes($snapshot['data_added']).' new data sent.');
            if ($snapshot['unreadable'] !== []) {
                $warnings[] = count($snapshot['unreadable']).' file(s) could not be read and are missing from this snapshot: '
                    .implode(', ', array_slice($snapshot['unreadable'], 0, 10));
                $run->appendLog(end($warnings));
            }
            $run->save();

            // The manifest moves forward only once the snapshot exists, so a
            // failed run is compared against the last good one next time.
            $previous->save($work.'/manifest.previous.json');
            $current->save($work.'/manifest.json');

            // 5. Retention
            try {
                $restic->applyRetention($site->retention_days);
                $this->markRemoved($site, $restic->snapshotIds());
            } catch (Throwable $e) {
                $warnings[] = 'Retention: '.$shell->redact($e->getMessage());
                $run->appendLog('Removing old snapshots failed: '.$shell->redact($e->getMessage()));
            }

            // 6. Scan
            try {
                if ($this->wordfence->configured() && ! $this->wordfence->isFresh()) {
                    try {
                        $this->wordfence->update();
                    } catch (Throwable $e) {
                        $run->appendLog('Wordfence feed: '.$e->getMessage());
                    }
                }

                $result = $this->scanner->scan($mirror, $current, $previous->count() > 0 ? $previous : null, $rules, $inventory);
                $this->record($run, $result['findings']);
                $run->scan_summary = $result['summary'];
                $run->appendLog('Scan: '.json_encode($result['summary']['counts']).'.');
            } catch (Throwable $e) {
                $warnings[] = 'Scan: '.$e->getMessage();
                $run->appendLog('Scan failed: '.$e->getMessage());
            }

            @unlink($dump);

            $run->status = $warnings === [] ? BackupStatus::Success : BackupStatus::Warning;
            $run->error = $warnings === [] ? null : implode("\n", $warnings);
        } catch (Throwable $e) {
            $run->status = BackupStatus::Failed;
            $run->error = $shell->redact($e->getMessage());
            $run->appendLog('Failed: '.$run->error);
            report($e);
        } finally {
            try {
                $channel?->close();
            } catch (Throwable $e) {
                $run->appendLog('Could not remove the temporary script: '.$shell->redact($e->getMessage()));
            }
            $connection->close();
            $restic->close();
            @unlink($work.'/'.self::DUMP);
        }

        $run->finished_at = now();
        $run->appendLog('Finished: '.$run->status->value.'.');
        $run->save();

        $site->forceFill(['last_run_at' => $run->finished_at, 'last_status' => $run->status])->saveQuietly();

        $this->alert($run);

        return $run;
    }

    /** @param list<array<string, mixed>> $findings */
    private function record(BackupRun $run, array $findings): void
    {
        $site = $run->site;
        $acknowledged = BackupFinding::query()
            ->where('backup_site_id', $site->getKey())
            ->whereNotNull('acknowledged_at')
            ->get(['fingerprint', 'acknowledged_at', 'acknowledged_by'])
            ->keyBy('fingerprint');

        // "OK for all sites" counts on every site.
        $global = BackupFinding::query()
            ->where('acknowledged_globally', true)
            ->whereNotNull('acknowledged_at')
            ->get(['fingerprint', 'acknowledged_at', 'acknowledged_by'])
            ->keyBy('fingerprint');

        foreach ($findings as $finding) {
            $fingerprint = hash('sha256', $finding['type'].'|'.($finding['path'] ?? '').'|'.($finding['basis'] ?? $finding['message']));
            $ack = $acknowledged->get($fingerprint) ?? $global->get($fingerprint);

            $run->findings()->create([
                'backup_site_id' => $site->getKey(),
                'severity' => $finding['severity'],
                'type' => $finding['type'],
                'path' => $finding['path'],
                'message' => $finding['message'],
                'details' => $finding['details'],
                'fingerprint' => $fingerprint,
                'acknowledged_at' => $ack?->acknowledged_at,
                'acknowledged_by' => $ack?->acknowledged_by,
                'acknowledged_globally' => $global->has($fingerprint),
            ]);
        }
    }

    /** @param list<string> $existing */
    private function markRemoved(BackupSite $site, array $existing): void
    {
        $site->runs()
            ->whereNotNull('snapshot_id')
            ->whereNull('removed_from_storage_at')
            ->whereNotIn('snapshot_id', $existing)
            ->update(['removed_from_storage_at' => now()]);
    }

    /**
     * Mail on a failed run, and on serious findings that were not there in
     * the previous run; the same problem is not mailed every night.
     */
    private function alert(BackupRun $run): void
    {
        $new = collect();
        if ($run->status !== BackupStatus::Failed) {
            $previousRun = $run->site->runs()
                ->where('id', '<', $run->getKey())
                ->whereIn('status', [BackupStatus::Success->value, BackupStatus::Warning->value])
                ->latest('id')
                ->first();
            $known = $previousRun ? $previousRun->findings()->pluck('fingerprint')->all() : [];

            $new = $run->findings()
                ->whereIn('severity', FindingSeverity::alerting())
                ->whereNull('acknowledged_at')
                ->whereNotIn('fingerprint', $known)
                ->get();
        }

        if ($run->status !== BackupStatus::Failed && $new->isEmpty()) {
            return;
        }

        $staff = User::query()->whereIn('role', ['admin', 'manager'])->get();
        if ($staff->isNotEmpty()) {
            Notification::send($staff, new BackupAlert($run, $new->count()));
        }
    }

    /** @param array<string, mixed> $inventory */
    private function readme(BackupSite $site, BackupRun $run, array $inventory): string
    {
        $detected = $site->detected ?? [];
        $config = self::workDir($site).'/'.self::MIRROR.'/wp-config.php';
        if (is_file($config)) {
            $parsed = WpConfig::parse((string) file_get_contents($config));
            unset($parsed['db_password']);
            $detected = array_filter($parsed, fn ($v) => $v !== null) + $detected;
            if (($site->detected ?? []) !== $detected) {
                $site->forceFill(['detected' => $detected])->saveQuietly();
            }
        }
        $prefix = (string) ($detected['table_prefix'] ?? '');
        $dbName = (string) ($site->db_name ?: ($detected['db_name'] ?? ''));

        $date = now()->format('Y-m-d H:i');
        $wp = $inventory['core']['version'] ?? '?';

        return <<<TXT
        OpenMSP backup — {$site->name} ({$site->url})
        Gemaakt / created: {$date}
        WordPress: {$wp}   Database: {$dbName}   Tabelprefix / table prefix: {$prefix}

        NEDERLANDS — handmatig terugzetten
        1. Upload de inhoud van public_html/ via SFTP naar de WordPress-map op de server.
           Verwijder eerst bestanden die niet in deze backup zitten als de site gehackt was.
        2. Importeer database.sql.gz via phpMyAdmin (Importeren) of met:
           gunzip -c database.sql.gz | mysql -u GEBRUIKER -p DATABASENAAM
           of met WP-CLI: wp db import database.sql   (eerst uitpakken)
        3. Controleer wp-config.php: databasenaam, gebruiker en wachtwoord moeten
           kloppen voor de server waarop je terugzet.

        ENGLISH — restoring by hand
        1. Upload the contents of public_html/ over SFTP to the WordPress folder.
           If the site was hacked, remove files that are not in this backup first.
        2. Import database.sql.gz with phpMyAdmin (Import) or:
           gunzip -c database.sql.gz | mysql -u USER -p DATABASE
           or with WP-CLI: wp db import database.sql   (unzip first)
        3. Check wp-config.php: database name, user and password must match the
           server you restore to.

        TXT;
    }

    public static function bytes(?int $bytes): string
    {
        $bytes = (int) $bytes;
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) $bytes : number_format($value, 1, ',', '.')).' '.$units[$i];
    }
}
