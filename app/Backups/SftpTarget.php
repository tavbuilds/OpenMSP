<?php

namespace App\Backups;

use App\Enums\SftpAuth;
use App\Enums\SiteProtocol;
use App\Models\BackupSite;

/**
 * One login for files: a customer's hosting account (SFTP, FTPS or FTP)
 * or the Storage Box (SFTP).
 *
 * Keys and known_hosts go to files in a private scratch folder that the
 * caller removes again; rclone and ssh both read them from there.
 */
final class SftpTarget
{
    /** Host names, IPv4 and IPv6 addresses; never a leading dash. */
    public const HOST_PATTERN = '/^(?!-)[A-Za-z0-9.:\[\]_-]{1,253}$/';

    /** Hosting and Storage Box logins; never a leading dash. */
    public const USERNAME_PATTERN = '/^(?!-)[A-Za-z0-9._@+-]{1,128}$/';

    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        public readonly ?string $password = null,
        public readonly ?string $privateKey = null,
        public ?string $hostKey = null,
        public readonly SiteProtocol $protocol = SiteProtocol::Sftp,
        public readonly bool $verifyTls = true,
    ) {
        // These end up as arguments to ssh, ssh-keyscan and rclone.
        if (preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw new BackupException(__('The host name :host is not valid.', ['host' => $host]));
        }
        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            throw new BackupException(__('The username :user is not valid.', ['user' => $username]));
        }
        if ($port < 1 || $port > 65535) {
            throw new BackupException(__('The port must be between 1 and 65535.'));
        }
    }

    public static function forSite(BackupSite $site): self
    {
        // FTP has no key login; only SFTP does.
        $useKey = $site->sftp_auth === SftpAuth::Key && ($site->protocol ?? SiteProtocol::Sftp) === SiteProtocol::Sftp;

        return new self(
            host: trim((string) $site->sftp_host),
            port: (int) ($site->sftp_port ?: 22),
            username: trim((string) $site->sftp_username),
            password: $useKey ? null : $site->sftp_password,
            privateKey: $useKey ? $site->sftp_private_key : null,
            hostKey: $site->sftp_host_key,
            protocol: $site->protocol ?? SiteProtocol::Sftp,
            verifyTls: (bool) ($site->ftp_verify_tls ?? true),
        );
    }

    public static function forStorageBox(): self
    {
        if (! BackupSettings::configured()) {
            throw new BackupException(__('The Storage Box is not set up yet. Fill it in under Backup storage.'));
        }

        return new self(
            host: (string) BackupSettings::boxHost(),
            port: BackupSettings::boxPort(),
            username: (string) BackupSettings::boxUsername(),
            password: BackupSettings::boxPrivateKey() ? null : BackupSettings::boxPassword(),
            privateKey: BackupSettings::boxPrivateKey(),
            hostKey: BackupSettings::boxHostKey(),
        );
    }

    /** @return list<string> */
    public function secrets(): array
    {
        return array_values(array_filter([$this->password, $this->privateKey]));
    }

    /**
     * rclone reads a remote from RCLONE_CONFIG_<NAME>_* variables, so no
     * config file with a password in it is ever written.
     *
     * @return array<string, string>
     */
    public function rcloneEnv(string $remote, Scratch $scratch, Shell $shell): array
    {
        $prefix = 'RCLONE_CONFIG_'.strtoupper($remote).'_';

        if ($this->protocol->isFtp()) {
            return $this->ftpEnv($prefix, $shell);
        }

        $env = [
            $prefix.'TYPE' => 'sftp',
            $prefix.'HOST' => $this->host,
            $prefix.'PORT' => (string) $this->port,
            $prefix.'USER' => $this->username,
            // No shell commands on the server: many hosts only allow SFTP.
            $prefix.'SHELL_TYPE' => 'none',
            $prefix.'DISABLE_HASHCHECK' => 'true',
            $prefix.'IDLE_TIMEOUT' => '60s',
        ];

        if ($this->privateKey !== null) {
            $env[$prefix.'KEY_FILE'] = $scratch->write('id_key', rtrim($this->privateKey)."\n", 0600);
        } elseif ($this->password !== null) {
            $env[$prefix.'PASS'] = $this->obscure($this->password, $shell);
        }

        if (filled($this->hostKey)) {
            $env[$prefix.'KNOWN_HOSTS_FILE'] = $scratch->write('known_hosts', rtrim((string) $this->hostKey)."\n", 0600);
        }

        return $env;
    }

    /**
     * rclone's ftp backend. FTPS uses explicit TLS (AUTH TLS on port 21),
     * or implicit TLS when the port is 990. FTP servers limit connections
     * per account, so rclone keeps to four.
     *
     * @return array<string, string>
     */
    private function ftpEnv(string $prefix, Shell $shell): array
    {
        $env = [
            $prefix.'TYPE' => 'ftp',
            $prefix.'HOST' => $this->host,
            $prefix.'PORT' => (string) $this->port,
            $prefix.'USER' => $this->username,
            $prefix.'CONCURRENCY' => '4',
            $prefix.'IDLE_TIMEOUT' => '60s',
        ];

        if ($this->password !== null) {
            $env[$prefix.'PASS'] = $this->obscure($this->password, $shell);
        }

        if ($this->protocol === SiteProtocol::Ftps) {
            $env[$prefix.($this->port === 990 ? 'TLS' : 'EXPLICIT_TLS')] = 'true';
            if (! $this->verifyTls) {
                $env[$prefix.'NO_CHECK_CERTIFICATE'] = 'true';
            }
        }

        return $env;
    }

    /**
     * ssh with the pinned host key. A password login goes through sshpass,
     * which reads it from SSHPASS rather than from the command line.
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    public function sshCommand(Scratch $scratch): array
    {
        if ($this->protocol->isFtp()) {
            throw new BackupException(__('The SSH method needs an SFTP login. With FTP, use the temporary PHP script for the database.'));
        }

        if (! filled($this->hostKey)) {
            throw new BackupException(__('The host key of :host is not known yet. Test the connection first.', ['host' => $this->host]));
        }

        $command = [];
        $env = [];
        $options = [
            '-p', (string) $this->port,
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile='.$scratch->write('known_hosts', rtrim((string) $this->hostKey)."\n", 0600),
            '-o', 'ConnectTimeout=20',
            '-o', 'ServerAliveInterval=30',
            '-o', 'LogLevel=ERROR',
        ];

        if ($this->privateKey !== null) {
            $options = [...$options,
                '-i', $scratch->write('id_key', rtrim($this->privateKey)."\n", 0600),
                '-o', 'IdentitiesOnly=yes',
                '-o', 'BatchMode=yes',
            ];
        } else {
            $command = ['sshpass', '-e'];
            $env['SSHPASS'] = (string) $this->password;
            $options = [...$options,
                '-o', 'PubkeyAuthentication=no',
                '-o', 'PreferredAuthentications=password,keyboard-interactive',
            ];
        }

        // Login and host never sit where ssh could read them as an option:
        // the user goes through -l and "--" ends option parsing.
        return [[...$command, 'ssh', ...$options, '-l', $this->username, '--', $this->host], $env];
    }

    /**
     * Trust on first use: fetch the server's host keys so every later
     * connection can insist on exactly these.
     */
    public function scanHostKey(Shell $shell): string
    {
        $result = $shell->run(['ssh-keyscan', '-T', '10', '-p', (string) $this->port, '--', $this->host], timeout: 30);
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $result->output())),
            fn (string $line) => $line !== '' && ! str_starts_with($line, '#'),
        ));

        if ($lines === []) {
            throw new BackupException(__('No SSH host key from :host on port :port. Check the host name and port.', [
                'host' => $this->host,
                'port' => $this->port,
            ]));
        }

        return implode("\n", $lines);
    }

    /** SHA256 fingerprints of known_hosts lines, for people to compare. */
    public static function fingerprints(?string $hostKey, Shell $shell): string
    {
        if (! filled($hostKey)) {
            return '';
        }

        $scratch = Scratch::make();
        try {
            $file = $scratch->write('known_hosts', rtrim((string) $hostKey)."\n");
            $result = $shell->run(['ssh-keygen', '-l', '-f', $file], timeout: 15);

            return trim($result->output());
        } finally {
            $scratch->remove();
        }
    }

    private function obscure(string $password, Shell $shell): string
    {
        $result = $shell->mustRun(['rclone', 'obscure', '-'], 'rclone obscure', input: $password, timeout: 15);

        return trim($result->output());
    }
}
