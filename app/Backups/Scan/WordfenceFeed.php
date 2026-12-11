<?php

namespace App\Backups\Scan;

use App\Backups\BackupException;
use App\Backups\BackupSettings;
use App\Support\PlatformSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Wordfence Intelligence vulnerability data (API v3, free API key).
 *
 * The scanner feed is downloaded at most once a day and reduced to an
 * index by "type:slug", so a scan only loads what it needs. Versions 1 and
 * 2 of this API stopped answering in March 2026; v3 needs the key.
 *
 * Vulnerability data provided by Wordfence Intelligence.
 */
class WordfenceFeed
{
    public const URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner';

    public function configured(): bool
    {
        return BackupSettings::wordfenceApiKey() !== null;
    }

    public function indexFile(): string
    {
        return BackupSettings::workPath('cache/wordfence/index.json');
    }

    public function isFresh(): bool
    {
        return is_file($this->indexFile()) && filemtime($this->indexFile()) > time() - 86400;
    }

    /** Download the feed and rebuild the index. */
    public function update(): int
    {
        $key = BackupSettings::wordfenceApiKey();
        if ($key === null) {
            throw new BackupException(__('No Wordfence API key is set.'));
        }

        $dir = dirname($this->indexFile());
        File::ensureDirectoryExists($dir);
        $raw = $dir.'/scanner.json';

        try {
            $response = Http::withToken($key)
                ->timeout(300)
                ->withOptions(['sink' => $raw])
                ->get(self::URL);
        } catch (Throwable $e) {
            $this->fail($e->getMessage());
        }

        if (! $response->successful()) {
            @unlink($raw);
            $this->fail('HTTP '.$response->status());
        }

        $previous = ini_get('memory_limit');
        @ini_set('memory_limit', '2048M');

        try {
            $data = json_decode((string) file_get_contents($raw), true);
            @unlink($raw);
            if (! is_array($data)) {
                $this->fail('The Wordfence feed was not valid JSON.');
            }

            $index = [];
            foreach ($data as $id => $record) {
                if (! is_array($record)) {
                    continue;
                }
                foreach ($record['software'] ?? [] as $software) {
                    $type = (string) ($software['type'] ?? '');
                    $slug = strtolower((string) ($software['slug'] ?? ''));
                    if ($type === '' || $slug === '') {
                        continue;
                    }

                    $ranges = [];
                    foreach ($software['affected_versions'] ?? [] as $range) {
                        if (is_array($range)) {
                            $ranges[] = [
                                (string) ($range['from_version'] ?? '*'),
                                (bool) ($range['from_inclusive'] ?? true),
                                (string) ($range['to_version'] ?? '*'),
                                (bool) ($range['to_inclusive'] ?? true),
                            ];
                        }
                    }
                    if ($ranges === []) {
                        continue;
                    }

                    $index[$type.':'.$slug][] = [
                        'id' => (string) ($record['id'] ?? $id),
                        'title' => (string) ($record['title'] ?? ''),
                        'cve' => $record['cve'] ?? null,
                        'score' => isset($record['cvss']['score']) ? (float) $record['cvss']['score'] : null,
                        'rating' => $record['cvss']['rating'] ?? null,
                        'ranges' => $ranges,
                        'patched' => array_values(array_map('strval', (array) ($software['patched_versions'] ?? []))),
                    ];
                }
            }
            unset($data);

            file_put_contents($this->indexFile(), json_encode($index, JSON_UNESCAPED_SLASHES));
        } finally {
            @ini_set('memory_limit', (string) $previous);
        }

        PlatformSettings::set(PlatformSettings::BACKUP_WORDFENCE_UPDATED_AT, now()->toIso8601String());
        PlatformSettings::forget(PlatformSettings::BACKUP_WORDFENCE_LAST_ERROR);

        return count($index);
    }

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $index = null;

    /**
     * Known vulnerabilities for this version of a plugin, theme or core.
     *
     * @param  'plugin'|'theme'|'core'  $type
     * @return list<array<string, mixed>>
     */
    public function lookup(string $type, string $slug, ?string $version): array
    {
        if ($version === null || $version === '') {
            return [];
        }

        if ($this->index === null) {
            $this->index = is_file($this->indexFile())
                ? (json_decode((string) file_get_contents($this->indexFile()), true) ?: [])
                : [];
        }

        $hits = [];
        foreach ($this->index[$type.':'.strtolower($slug)] ?? [] as $vuln) {
            foreach ($vuln['ranges'] as [$from, $fromInc, $to, $toInc]) {
                if (self::inRange($version, $from, $fromInc, $to, $toInc)) {
                    $hits[] = $vuln;
                    break;
                }
            }
        }

        return $hits;
    }

    public static function inRange(string $version, string $from, bool $fromInclusive, string $to, bool $toInclusive): bool
    {
        if ($from !== '*' && $from !== '') {
            $cmp = version_compare($version, $from);
            if ($cmp < 0 || ($cmp === 0 && ! $fromInclusive)) {
                return false;
            }
        }

        if ($to !== '*' && $to !== '') {
            $cmp = version_compare($version, $to);
            if ($cmp > 0 || ($cmp === 0 && ! $toInclusive)) {
                return false;
            }
        }

        return true;
    }

    public static function link(string $id): string
    {
        return 'https://www.wordfence.com/threat-intel/vulnerabilities/id/'.rawurlencode($id);
    }

    private function fail(string $message): never
    {
        PlatformSettings::set(PlatformSettings::BACKUP_WORDFENCE_LAST_ERROR, $message);

        throw new BackupException(__('Wordfence feed update failed: :error', ['error' => $message]));
    }
}
