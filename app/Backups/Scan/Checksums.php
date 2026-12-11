<?php

namespace App\Backups\Scan;

use App\Backups\BackupSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reference md5 sums from WordPress.org for core and for plugins in the
 * public directory. Each answer is cached on disk: a released version
 * never changes.
 */
class Checksums
{
    /**
     * @return array<string, string>|null path => md5, null when unknown
     */
    public function core(string $version, ?string $locale): ?array
    {
        foreach (array_unique(array_filter([$locale, 'en_US'])) as $loc) {
            $data = $this->cached('core-'.$version.'-'.$loc, function () use ($version, $loc) {
                $response = Http::timeout(30)->get('https://api.wordpress.org/core/checksums/1.0/', [
                    'version' => $version,
                    'locale' => $loc,
                ]);

                return $response->successful() ? $response->json() : null;
            });

            $sums = $data['checksums'] ?? null;
            if (is_array($sums) && isset($sums[$version]) && is_array($sums[$version])) {
                $sums = $sums[$version];
            }
            if (is_array($sums) && $sums !== []) {
                return array_map('strval', $sums);
            }
        }

        return null;
    }

    /**
     * @return array<string, list<string>>|null path => accepted md5 sums
     */
    public function plugin(string $slug, string $version): ?array
    {
        if (! preg_match('/^[a-z0-9._-]+$/i', $slug) || ! preg_match('/^[a-z0-9._-]+$/i', $version)) {
            return null;
        }

        $data = $this->cached('plugin-'.$slug.'-'.$version, function () use ($slug, $version) {
            $response = Http::timeout(30)->get('https://downloads.wordpress.org/plugin-checksums/'.$slug.'/'.$version.'.json');
            if ($response->status() === 404) {
                return ['missing' => true];
            }

            return $response->successful() ? $response->json() : null;
        });

        if (! is_array($data) || ! isset($data['files']) || ! is_array($data['files'])) {
            return null;
        }

        $sums = [];
        foreach ($data['files'] as $path => $hashes) {
            $md5 = $hashes['md5'] ?? null;
            $sums[(string) $path] = array_values(array_map('strval', is_array($md5) ? $md5 : [$md5]));
        }

        return $sums;
    }

    /**
     * @param  callable(): mixed  $fetch
     */
    private function cached(string $key, callable $fetch): mixed
    {
        $dir = BackupSettings::workPath('cache/checksums');
        $file = $dir.'/'.preg_replace('/[^A-Za-z0-9._-]/', '_', $key).'.json';

        if (is_file($file)) {
            return json_decode((string) file_get_contents($file), true);
        }

        try {
            $data = $fetch();
        } catch (Throwable) {
            return null;
        }

        // Only definite answers are cached; a time-out is tried again next run.
        if ($data !== null) {
            File::ensureDirectoryExists($dir);
            file_put_contents($file, json_encode($data));
        }

        return $data;
    }
}
