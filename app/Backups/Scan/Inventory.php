<?php

namespace App\Backups\Scan;

/**
 * What is installed: WordPress version and locale, plugins and themes with
 * their versions, read from the file headers like WordPress itself does.
 */
final class Inventory
{
    /**
     * @return array{
     *     core: array{version: ?string, locale: ?string},
     *     plugins: array<string, array{name: string, version: ?string, file: string}>,
     *     mu_plugins: list<string>,
     *     themes: array<string, array{name: string, version: ?string}>
     * }
     */
    public static function read(string $root): array
    {
        return [
            'core' => self::core($root),
            'plugins' => self::plugins($root.'/wp-content/plugins'),
            'mu_plugins' => self::muPlugins($root.'/wp-content/mu-plugins'),
            'themes' => self::themes($root.'/wp-content/themes'),
        ];
    }

    /** @return array{version: ?string, locale: ?string} */
    private static function core(string $root): array
    {
        $file = $root.'/wp-includes/version.php';
        if (! is_file($file)) {
            return ['version' => null, 'locale' => null];
        }

        $src = (string) file_get_contents($file);
        preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $v);
        preg_match('/\$wp_local_package\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $l);

        return ['version' => $v[1] ?? null, 'locale' => $l[1] ?? null];
    }

    /** @return array<string, array{name: string, version: ?string, file: string}> */
    private static function plugins(string $dir): array
    {
        $plugins = [];
        if (! is_dir($dir)) {
            return $plugins;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;

            if (is_dir($path)) {
                foreach (glob($path.'/*.php') ?: [] as $file) {
                    $headers = self::headers($file, ['Plugin Name', 'Version']);
                    if ($headers['Plugin Name'] !== null) {
                        $plugins[$entry] = [
                            'name' => $headers['Plugin Name'],
                            'version' => $headers['Version'],
                            'file' => $entry.'/'.basename($file),
                        ];
                        break;
                    }
                }
            } elseif (str_ends_with($entry, '.php')) {
                $headers = self::headers($path, ['Plugin Name', 'Version']);
                if ($headers['Plugin Name'] !== null) {
                    $slug = basename($entry, '.php');
                    $plugins[$slug] = ['name' => $headers['Plugin Name'], 'version' => $headers['Version'], 'file' => $entry];
                }
            }
        }

        ksort($plugins);

        return $plugins;
    }

    /** @return list<string> */
    private static function muPlugins(string $dir): array
    {
        return is_dir($dir)
            ? array_values(array_map('basename', glob($dir.'/*.php') ?: []))
            : [];
    }

    /** @return array<string, array{name: string, version: ?string}> */
    private static function themes(string $dir): array
    {
        $themes = [];
        foreach (glob($dir.'/*/style.css') ?: [] as $style) {
            $headers = self::headers($style, ['Theme Name', 'Version']);
            if ($headers['Theme Name'] !== null) {
                $themes[basename(dirname($style))] = ['name' => $headers['Theme Name'], 'version' => $headers['Version']];
            }
        }

        ksort($themes);

        return $themes;
    }

    /**
     * WordPress reads headers from the first 8 KB only; so do we.
     *
     * @param  list<string>  $names
     * @return array<string, ?string>
     */
    public static function headers(string $file, array $names): array
    {
        $fh = @fopen($file, 'rb');
        $data = $fh ? (string) fread($fh, 8192) : '';
        if ($fh) {
            fclose($fh);
        }
        $data = str_replace("\r", "\n", $data);

        $out = [];
        foreach ($names as $name) {
            $out[$name] = preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*'.preg_quote($name, '/').':(.*)$/mi', $data, $m) === 1
                ? (trim(preg_replace('/\s*(?:\*\/|\?>).*/', '', $m[1]) ?? '') ?: null)
                : null;
        }

        return $out;
    }
}
