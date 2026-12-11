<?php

namespace App\Backups;

/**
 * mysqldump, mysql and md5sum over SSH. The database password goes over
 * stdin, so it never shows in a process list on either side.
 */
class SshChannel implements SiteChannel
{
    /** MariaDB 11 may only ship the mariadb-* names. */
    private const DUMP = '"$(command -v mysqldump || command -v mariadb-dump)"';

    private const MYSQL = '"$(command -v mysql || command -v mariadb)"';

    /** @var array<string, ?string>|null */
    private ?array $db = null;

    public function __construct(
        private readonly SiteConnection $connection,
    ) {}

    public function close(): void {}

    public function ping(): array
    {
        $result = $this->connection->ssh('{ command -v mysqldump || command -v mariadb-dump; } >/dev/null && command -v gzip >/dev/null && echo ok', timeout: 60);

        // 255 is ssh's own exit code: the login itself did not work.
        if ($result->exitCode() === 255) {
            throw new BackupException(__('The SSH login failed (:error). With a key: is the public key added in the control panel, and does the account have SSH access?', [
                'error' => $this->connection->shell->explain($result),
            ]));
        }
        if (! str_contains($result->output(), 'ok')) {
            throw new BackupException(__('SSH works, but mysqldump or gzip is not available on the server: :error', [
                'error' => $this->connection->shell->explain($result),
            ]));
        }

        $db = $this->db();
        $tables = $this->connection->ssh($this->withPassword(self::MYSQL.' '.$this->mysqlArgs().' -N -e "SHOW TABLES"'), $db['password']."\n", timeout: 60);
        if (! $tables->successful()) {
            throw new BackupException(__('Database connection failed: :error', ['error' => $this->connection->shell->explain($tables)]));
        }

        return [
            'ok' => true,
            'db_name' => $db['name'],
            'table_prefix' => $db['prefix'],
            'tables' => count(array_filter(explode("\n", trim($tables->output())))),
        ];
    }

    public function dump(string $file): void
    {
        $db = $this->db();
        $tables = '';

        if ($this->connection->site->db_prefix_only && filled($db['prefix'])) {
            $list = $this->connection->ssh($this->withPassword(self::MYSQL.' '.$this->mysqlArgs().' -N -e "SHOW TABLES"'), $db['password']."\n", timeout: 120);
            $names = array_filter(
                array_map('trim', explode("\n", $list->output())),
                fn (string $t) => $t !== '' && str_starts_with($t, (string) $db['prefix']),
            );
            $tables = ' '.implode(' ', array_map('escapeshellarg', $names));
        }

        $dump = self::DUMP.' '.$this->mysqlArgs(withDatabase: false)
            .' --single-transaction --quick --skip-lock-tables --no-tablespaces --hex-blob --default-character-set=utf8mb4 '
            .escapeshellarg((string) $db['name']).$tables;

        $remote = $this->withPassword('{ '.$dump." && echo '-- OpenMSP dump completed'; } | gzip -c");
        $result = $this->connection->ssh($remote, $db['password']."\n", $file, 6 * 3600);

        if (! $result->successful()) {
            @unlink($file);
            throw new BackupException(__('The database dump failed: :error', ['error' => $this->connection->shell->explain($result)]));
        }

        DumpFile::verify($file);
    }

    public function hashes(ExcludeRules $rules): ?array
    {
        $names = ['*.php', '*.phtml', '*.phar', '*.php[345789]', '*.pht', '*.inc', '*.js', '.htaccess', '.user.ini', '*.ini', '*.htm', '*.html', '*.svg', '*.ico', '*.suspected'];
        $expr = implode(' -o ', array_map(fn ($n) => '-iname '.escapeshellarg($n), $names));
        $command = 'cd '.$this->connection->remoteDirArgument().' && find . -type f \( '.$expr.' \) -print0 | xargs -0 -r md5sum; echo "#done"';

        $file = $this->connection->scratch()->file('hashes.txt');
        $result = $this->connection->ssh($command, null, $file, 3 * 3600);
        if (! $result->successful() || ! is_file($file)) {
            return null;
        }

        $hashes = [];
        $done = false;
        $fh = fopen($file, 'rb');
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");
            if ($line === '#done') {
                $done = true;

                continue;
            }
            if (preg_match('/^([a-f0-9]{32})\s+\*?\.\/(.+)$/', $line, $m) === 1 && ! $rules->excludes($m[2])) {
                $hashes[$m[2]] = $m[1];
            }
        }
        fclose($fh);
        @unlink($file);

        return $done ? $hashes : null;
    }

    public function import(string $file): void
    {
        $db = $this->db();
        $name = 'openmsp-import-'.bin2hex(random_bytes(8)).'.sql.gz';
        $this->connection->upload($file, $name);

        $path = $this->connection->site->remotePath();
        $remoteFile = escapeshellarg(($path === '' ? '' : $path.'/').$name);
        $command = $this->withPassword('gunzip -c '.$remoteFile.' | '.self::MYSQL.' '.$this->mysqlArgs().'; rc=$?; rm -f '.$remoteFile.'; exit $rc');
        $result = $this->connection->ssh($command, $db['password']."\n", timeout: 6 * 3600);

        if (! $result->successful()) {
            throw new BackupException(__('Loading the database failed: :error', ['error' => $this->connection->shell->explain($result)]));
        }
    }

    private function withPassword(string $command): string
    {
        return 'IFS= read -r OMSP_P; export MYSQL_PWD="$OMSP_P"; '.$command;
    }

    private function mysqlArgs(bool $withDatabase = true): string
    {
        $db = $this->db();
        $host = WpConfig::splitHost($db['host']);
        $args = '-u '.escapeshellarg((string) $db['user']);

        if ($host['socket']) {
            $args .= ' --socket='.escapeshellarg($host['socket']);
        } else {
            $args .= ' -h '.escapeshellarg($host['host']);
            if ($host['port']) {
                $args .= ' -P '.(int) $host['port'];
            }
        }

        return $withDatabase ? $args.' '.escapeshellarg((string) $db['name']) : $args;
    }

    /** @return array{host: ?string, name: ?string, user: ?string, password: ?string, prefix: ?string} */
    private function db(): array
    {
        if ($this->db !== null) {
            return $this->db;
        }

        $site = $this->connection->site;
        $config = $this->connection->readWpConfig();
        $db = [
            'host' => $site->db_host ?: $config['db_host'],
            'name' => $site->db_name ?: $config['db_name'],
            'user' => $site->db_username ?: $config['db_user'],
            'password' => $site->db_password ?: $config['db_password'],
            'prefix' => $config['table_prefix'],
        ];

        if (! filled($db['name']) || ! filled($db['user'])) {
            throw new BackupException(__('No database name or user in wp-config.php. Fill them in on the site.'));
        }

        $this->connection->shell->hide([$db['password']]);

        return $this->db = $db;
    }
}
