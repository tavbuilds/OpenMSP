<?php

namespace App\Backups;

use App\Models\BackupSite;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A PHP script with a random name and a one-time token, uploaded over SFTP
 * for the length of one job and deleted at the end. It stops answering on
 * its own after two hours, should the delete ever fail.
 */
class AgentChannel implements SiteChannel
{
    public const LIFETIME_SECONDS = 7200;

    private ?string $file = null;

    private ?string $token = null;

    public function __construct(
        private readonly SiteConnection $connection,
    ) {}

    private function site(): BackupSite
    {
        return $this->connection->site;
    }

    public function deploy(): void
    {
        if ($this->file !== null) {
            return;
        }

        $url = $this->site()->siteUrl();
        if (! str_starts_with($url, 'https://') && ! app()->environment('local', 'testing')) {
            throw new BackupException(__('The site address must start with https:// for the temporary script. Use SSH for this site instead.'));
        }

        $this->token = Str::random(48);
        $this->file = 'openmsp-'.Str::lower(Str::random(24)).'.php';
        $this->connection->shell->hide([$this->token]);

        $stub = (string) file_get_contents(resource_path('backup-agent/agent.php.stub'));
        $script = strtr($stub, [
            '{{TOKEN_HASH}}' => hash('sha256', $this->token),
            '{{EXPIRES}}' => (string) (time() + self::LIFETIME_SECONDS),
        ]);

        $this->connection->write($this->file, $script);
    }

    public function close(): void
    {
        if ($this->file === null) {
            return;
        }

        try {
            $this->post('cleanup', [], timeout: 30);
        } catch (\Throwable) {
            // The SFTP delete below is the one that counts.
        }

        $this->connection->delete($this->file);
        $this->file = null;
        $this->token = null;
    }

    public function ping(): array
    {
        $response = $this->post('ping', $this->credentials(), timeout: 60);
        $data = $response->json();

        if (! is_array($data) || ! ($data['ok'] ?? false)) {
            throw new BackupException(__('The temporary script answered with an error: :error', [
                'error' => $this->errorFrom($response),
            ]));
        }

        return $data;
    }

    public function dump(string $file): void
    {
        $response = $this->post('dump', [
            ...$this->credentials(),
            'prefix_only' => $this->site()->db_prefix_only ? '1' : '',
        ], sink: $file, timeout: 6 * 3600);

        if (! $response->successful()) {
            $body = is_file($file) ? (string) file_get_contents($file, length: 2000) : '';
            @unlink($file);
            $error = json_decode($body, true)['error'] ?? ('HTTP '.$response->status());
            throw new BackupException(__('The database dump failed: :error', ['error' => $error]));
        }

        if ($response->header('X-OpenMSP-Encoding') === 'plain') {
            DumpFile::gzipInPlace($file);
        }

        DumpFile::verify($file);
    }

    public function hashes(ExcludeRules $rules): ?array
    {
        $tmp = $this->connection->scratch()->file('hashes.ndjson');
        $response = $this->post('hash', ['excludes' => json_encode($rules->regexes())], sink: $tmp, timeout: 3 * 3600);

        if (! $response->successful()) {
            return null;
        }

        $hashes = [];
        $done = false;
        $fh = fopen($tmp, 'rb');
        while (($line = fgets($fh)) !== false) {
            $row = json_decode($line, true);
            if (! is_array($row)) {
                continue;
            }
            if (($row[0] ?? null) === '#done') {
                $done = true;

                continue;
            }
            if (isset($row[0], $row[3]) && is_string($row[3])) {
                $hashes[(string) $row[0]] = $row[3];
            }
        }
        fclose($fh);
        @unlink($tmp);

        // A list cut short by a time limit would make every missing file
        // look deleted; better to have no list at all.
        return $done ? $hashes : null;
    }

    public function import(string $file): void
    {
        $name = 'openmsp-'.Str::lower(Str::random(20)).'.sql.gz';
        $this->connection->upload($file, $name);

        try {
            $response = $this->post('import', [...$this->credentials(), 'file' => $name], timeout: 6 * 3600);
        } finally {
            $this->connection->delete($name);
        }

        if (! $response->successful() || ! ($response->json('ok') ?? false)) {
            throw new BackupException(__('Loading the database failed: :error', ['error' => $this->errorFrom($response)]));
        }
    }

    /**
     * Overrides from the site form; the script reads wp-config.php for
     * anything not sent.
     *
     * @return array<string, string>
     */
    private function credentials(): array
    {
        $site = $this->site();

        return array_filter([
            'db_host' => (string) $site->db_host,
            'db_name' => (string) $site->db_name,
            'db_user' => (string) $site->db_username,
            'db_password' => (string) $site->db_password,
        ], fn ($v) => $v !== '');
    }

    /** @param array<string, string> $data */
    private function post(string $action, array $data, ?string $sink = null, int $timeout = 600): Response
    {
        $this->deploy();

        $request = Http::asForm()
            ->timeout($timeout)
            ->connectTimeout(20)
            ->withHeaders(['User-Agent' => 'OpenMSP-Backup/1'])
            ->withOptions($sink ? ['sink' => $sink] : []);

        try {
            $response = $request->post($this->site()->siteUrl().'/'.$this->file, [
                ...$data,
                'token' => (string) $this->token,
                'action' => $action,
            ]);
        } catch (ConnectionException $e) {
            throw new BackupException(__('The site did not answer: :error', [
                'error' => $this->connection->shell->redact($e->getMessage()),
            ]));
        }

        if ($response->status() === 404) {
            throw new BackupException(__('The temporary script was not reachable at :url. Check that the site address points at the WordPress folder.', [
                'url' => $this->site()->siteUrl().'/'.$this->file,
            ]));
        }

        return $response;
    }

    private function errorFrom(Response $response): string
    {
        $json = $response->json();
        if (is_array($json) && isset($json['error'])) {
            return $this->connection->shell->redact((string) $json['error']);
        }

        return 'HTTP '.$response->status().': '.Str::limit(strip_tags($response->body()), 200);
    }
}
