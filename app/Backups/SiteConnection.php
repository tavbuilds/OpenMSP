<?php

namespace App\Backups;

use App\Models\BackupSite;
use Illuminate\Contracts\Process\ProcessResult;

/**
 * Everything OpenMSP does on a customer's hosting account: SFTP through
 * rclone (remote "site:") and, when allowed, commands over SSH.
 */
class SiteConnection
{
    public const REMOTE = 'site';

    private ?Scratch $scratch = null;

    /** @var array<string, string> */
    private array $env = [];

    private SftpTarget $target;

    public function __construct(
        public readonly BackupSite $site,
        public readonly Shell $shell,
    ) {
        $this->target = SftpTarget::forSite($site);
        $this->shell->hide([...$this->target->secrets(), $site->db_password]);
    }

    public function open(): static
    {
        if ($this->scratch !== null) {
            return $this;
        }

        $this->ensureHostKey();
        $this->scratch = Scratch::make();
        $this->env = $this->target->rcloneEnv(self::REMOTE, $this->scratch, $this->shell);

        return $this;
    }

    public function close(): void
    {
        $this->scratch?->remove();
        $this->scratch = null;
        $this->env = [];
    }

    /** Pin the host key on first contact (trust on first use). */
    public function ensureHostKey(): void
    {
        if (filled($this->site->sftp_host_key) || $this->target->protocol->isFtp()) {
            return; // FTP has no host key; FTPS relies on its certificate
        }

        $key = $this->target->scanHostKey($this->shell);
        $this->site->forceFill(['sftp_host_key' => $key]);
        if ($this->site->exists) {
            $this->site->saveQuietly();
        }
        $this->target->hostKey = $key;
    }

    public function scratch(): Scratch
    {
        return $this->open()->scratch;
    }

    /** "site:<wp path>/<relative>" */
    public function remote(string $relative = '', ?string $base = null): string
    {
        $base ??= $this->site->remotePath();
        $relative = ltrim($relative, '/');
        $path = $base === '' ? $relative : ($relative === '' ? $base : rtrim($base, '/').'/'.$relative);

        return self::REMOTE.':'.$path;
    }

    /**
     * @param  list<string>  $args
     */
    public function rclone(array $args, ?string $input = null, int $timeout = 3600, ?string $cwd = null, ?callable $output = null): ProcessResult
    {
        $this->open();

        return $this->shell->run(
            ['rclone', ...$args, '--contimeout=20s', '--timeout=5m', '--log-level=ERROR'],
            $this->env,
            $cwd,
            $input,
            $timeout,
            $output,
        );
    }

    /**
     * @param  list<string>  $args
     */
    public function mustRclone(array $args, string $what, ?string $input = null, int $timeout = 3600): ProcessResult
    {
        $result = $this->rclone($args, $input, $timeout);
        if (! $result->successful()) {
            throw new BackupException($what.': '.$this->shell->explain($result));
        }

        return $result;
    }

    public function read(string $relative, ?string $base = null): string
    {
        return $this->mustRclone(['cat', $this->remote($relative, $base)], str_replace(':file', $relative, 'Reading :file'), timeout: 120)->output();
    }

    public function exists(string $relative, ?string $base = null): bool
    {
        $result = $this->rclone(['lsjson', '--files-only', '--no-modtime', $this->remote($relative, $base)], timeout: 120);

        return $result->successful() && str_contains($result->output(), '"Name"');
    }

    public function write(string $relative, string $contents): void
    {
        $this->mustRclone(['rcat', $this->remote($relative)], str_replace(':file', $relative, 'Uploading :file'), $contents, 300);
    }

    public function upload(string $localFile, string $relative): void
    {
        $this->mustRclone(['copyto', $localFile, $this->remote($relative)], str_replace(':file', $relative, 'Uploading :file'));
    }

    public function delete(string $relative): void
    {
        $this->rclone(['deletefile', $this->remote($relative)], timeout: 120);
    }

    /**
     * Names in one folder; folders end in "/".
     *
     * @return list<string>|null null when the folder does not exist
     */
    public function list(string $absoluteOrRelative): ?array
    {
        $result = $this->rclone(['lsjson', '--max-depth', '1', '--no-modtime', self::REMOTE.':'.$absoluteOrRelative], timeout: 120);
        if (! $result->successful()) {
            return null;
        }

        $items = json_decode($result->output(), true);
        if (! is_array($items)) {
            return null;
        }

        return array_values(array_map(
            fn (array $item) => $item['Name'].(($item['IsDir'] ?? false) ? '/' : ''),
            $items,
        ));
    }

    /**
     * Find the WordPress folder: the configured one first, then the usual
     * names on cPanel, DirectAdmin, Plesk and friends.
     *
     * @return array{path: string, config_path: string}|null
     */
    public function detectWordPress(): ?array
    {
        $host = (string) parse_url($this->site->siteUrl(), PHP_URL_HOST);
        $bare = preg_replace('/^www\./', '', $host);
        $candidates = array_values(array_unique(array_filter([
            $this->site->remotePath(),
            'public_html',
            '',
            'httpdocs',
            'htdocs',
            'www',
            'web',
            'html',
            'public',
            $bare ? 'domains/'.$bare.'/public_html' : null,
            $host ? 'domains/'.$host.'/public_html' : null,
            $bare ? 'public_html/'.$bare : null,
            $bare ? $bare : null,
            $bare ? $bare.'/httpdocs' : null,
            $bare ? 'sites/'.$bare : null,
        ], fn ($c) => $c !== null)));

        foreach ($candidates as $path) {
            $names = $this->list($path);
            if ($names === null || ! in_array('wp-settings.php', $names, true)) {
                continue;
            }

            if (in_array('wp-config.php', $names, true)) {
                return ['path' => $path, 'config_path' => ltrim($path.'/wp-config.php', '/')];
            }

            // WordPress allows wp-config.php one folder up.
            $parent = $path === '' ? null : (dirname($path) === '.' ? '' : dirname($path));
            if ($parent !== null && in_array('wp-config.php', $this->list($parent) ?? [], true)) {
                return ['path' => $path, 'config_path' => ltrim($parent.'/wp-config.php', '/')];
            }
        }

        return null;
    }

    /** @return array<string, ?string> */
    public function readWpConfig(): array
    {
        $base = $this->site->remotePath();
        if ($this->exists('wp-config.php')) {
            return WpConfig::parse($this->read('wp-config.php'));
        }

        $parent = $base === '' ? null : (dirname($base) === '.' ? '' : dirname($base));
        if ($parent !== null && $this->exists('wp-config.php', $parent)) {
            return WpConfig::parse($this->read('wp-config.php', $parent));
        }

        throw new BackupException(__('wp-config.php was not found in :path.', ['path' => $base === '' ? '/' : $base]));
    }

    /**
     * Run a command on the server. With $stdoutFile the output streams to
     * that file instead of into memory, which is what a database dump needs.
     */
    public function ssh(string $remoteCommand, ?string $input = null, ?string $stdoutFile = null, int $timeout = 7200): ProcessResult
    {
        [$command, $env] = $this->target->sshCommand($this->scratch());
        $command[] = $remoteCommand;

        if ($stdoutFile !== null) {
            $env['OMSP_OUT'] = $stdoutFile;
            $command = ['sh', '-c', '"$@" > "$OMSP_OUT"', 'sh', ...$command];
        }

        return $this->shell->run($command, $env, input: $input, timeout: $timeout);
    }

    /** Absolute or login-relative WordPress folder, quoted for a remote shell. */
    public function remoteDirArgument(): string
    {
        $path = $this->site->remotePath();

        return $path === '' ? '.' : escapeshellarg($path);
    }
}
