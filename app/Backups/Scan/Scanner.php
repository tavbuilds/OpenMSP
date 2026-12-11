<?php

namespace App\Backups\Scan;

use App\Backups\ExcludeRules;
use App\Backups\Manifest;
use Throwable;

/**
 * Looks through the mirror of one site after a backup.
 *
 * Order matters: files that match WordPress.org's checksums are marked
 * clean first and skipped by everything after, which keeps the pattern
 * rules away from the hundreds of thousands of lines nobody needs to read.
 */
class Scanner
{
    public const MAX_PER_TYPE = 100;

    public const MAX_SCAN_BYTES = 5 * 1024 * 1024;

    /** @var array<string, true> */
    private array $clean = [];

    /** @var list<array<string, mixed>> */
    private array $findings = [];

    /** @var array<string, int> */
    private array $perType = [];

    /** @var array<string, int> */
    private array $overflow = [];

    public function __construct(
        private readonly Checksums $checksums,
        private readonly WordfenceFeed $wordfence,
    ) {}

    /**
     * @param  array<string, mixed>  $inventory
     * @return array{findings: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function scan(string $root, Manifest $current, ?Manifest $previous, ExcludeRules $rules, array $inventory): array
    {
        $this->clean = [];
        $this->findings = [];
        $this->perType = [];
        $this->overflow = [];

        $summary = [
            'wordpress' => $inventory['core']['version'] ?? null,
            'core_verified' => false,
            'plugins_verified' => [],
            'plugins_unverified' => [],
            'files_scanned' => 0,
            'changes' => null,
            'wordfence' => $this->wordfence->configured() ? (is_file($this->wordfence->indexFile()) ? 'ok' : 'no_data') : 'off',
        ];

        // The site itself first, then any other WordPress installed in a
        // subfolder (an old copy, a staging site): those are checked the
        // same way, and are often the ones nobody keeps up to date.
        $installs = ['' => $inventory];
        foreach (self::nestedInstalls($current) as $prefix) {
            $installs[$prefix] = Inventory::read($root.'/'.rtrim($prefix, '/'));
        }
        $summary['nested'] = array_values(array_filter(array_keys($installs)));

        foreach ($installs as $prefix => $install) {
            try {
                $verified = $this->verifyCore($root, $current, $rules, $install, $prefix);
                if ($prefix === '') {
                    $summary['core_verified'] = $verified;
                }
            } catch (Throwable $e) {
                $this->add('info', 'scan_error', $prefix ?: null, __('WordPress core could not be checked: :error', ['error' => $e->getMessage()]));
            }

            foreach ($install['plugins'] ?? [] as $slug => $plugin) {
                try {
                    $ok = $this->verifyPlugin($root, $current, (string) $slug, $plugin['version'] ?? null, $prefix);
                } catch (Throwable) {
                    $ok = false;
                }
                $summary[$ok ? 'plugins_verified' : 'plugins_unverified'][] = $prefix.$slug;
            }
        }

        $summary['files_scanned'] = $this->scanFiles($root, $current);

        if ($previous !== null && $previous->count() > 0) {
            $summary['changes'] = $this->reportChanges($current, $previous);
        }

        foreach ($installs as $prefix => $install) {
            $this->reportVulnerabilities($install, $prefix);
        }

        foreach ($this->overflow as $type => $count) {
            $this->findings[] = [
                'severity' => 'info',
                'type' => $type,
                'path' => null,
                'message' => __(':count more of this kind were not listed one by one.', ['count' => $count]),
                'details' => ['overflow' => $count],
                'basis' => 'overflow',
            ];
        }

        $counts = array_fill_keys(['critical', 'high', 'medium', 'low', 'info'], 0);
        foreach ($this->findings as $finding) {
            $counts[$finding['severity']]++;
        }
        $summary['counts'] = $counts;

        return ['findings' => $this->findings, 'summary' => $summary];
    }

    /**
     * Folders (ending in "/") that hold another WordPress next to the site.
     *
     * @return list<string>
     */
    public static function nestedInstalls(Manifest $current): array
    {
        $found = [];
        foreach (array_keys($current->files) as $path) {
            if (str_ends_with($path, '/wp-includes/version.php')) {
                $prefix = substr($path, 0, -strlen('wp-includes/version.php'));
                if ($current->has($prefix.'wp-settings.php')) {
                    $found[] = $prefix;
                }
            }
        }
        sort($found);

        return $found;
    }

    /** @param array<string, mixed> $inventory */
    private function verifyCore(string $root, Manifest $current, ExcludeRules $rules, array $inventory, string $prefix = ''): bool
    {
        $version = $inventory['core']['version'] ?? null;
        if (! $version) {
            if ($prefix === '') {
                $this->add('medium', 'scan_error', null, __('No WordPress version found (wp-includes/version.php).'));
            }

            return false;
        }

        $sums = $this->checksums->core($version, $inventory['core']['locale'] ?? null);
        if ($sums === null) {
            $this->add('info', 'scan_error', $prefix ?: null, __('WordPress.org has no checksums for WordPress :version.', ['version' => $version]));

            return false;
        }

        $missing = [];
        foreach ($sums as $relative => $md5) {
            $path = $prefix.$relative;
            if (str_starts_with($relative, 'wp-content/') || $rules->excludes($path)) {
                continue;
            }

            if (! $current->has($path)) {
                $missing[] = $path;

                continue;
            }

            $actual = $current->md5($path) ?? (md5_file($root.'/'.$path) ?: null);
            if ($actual === $md5) {
                $this->clean[$path] = true;
            } else {
                $this->add('high', 'core_modified', $path, __('This file differs from WordPress :version as released.', ['version' => $version]), [], $actual);
            }
        }

        if ($missing !== []) {
            $this->add('low', 'core_missing', $prefix ?: null, __(':count WordPress core file(s) are missing.', ['count' => count($missing)]), [
                'files' => array_slice($missing, 0, 50),
            ], md5(implode('|', $missing)));
        }

        foreach (array_keys($current->files) as $path) {
            if ($prefix !== '' && ! str_starts_with($path, $prefix)) {
                continue;
            }
            $relative = substr($path, strlen($prefix));

            if ((str_starts_with($relative, 'wp-admin/') || str_starts_with($relative, 'wp-includes/'))
                && ! isset($sums[$relative])
                && Manifest::isCode($path)) {
                $this->add('medium', 'core_unknown', $path, __('This file is not part of WordPress :version.', ['version' => $version]), [], $current->md5($path));
            }

            // Loose PHP files next to WordPress itself.
            if (! str_contains($relative, '/') && ! isset($sums[$relative]) && $this->isPhp($relative)
                && ! in_array($relative, ['wp-config.php', 'wp-config-backup.php'], true)) {
                $this->add('medium', 'core_unknown', $path, __('PHP file in the WordPress folder that is not part of WordPress.'), [], $current->md5($path));
            }
        }

        return true;
    }

    private function verifyPlugin(string $root, Manifest $current, string $slug, ?string $version, string $base = ''): bool
    {
        if ($version === null || ! is_dir($root.'/'.$base.'wp-content/plugins/'.$slug)) {
            return false;
        }

        $sums = $this->checksums->plugin($slug, $version);
        if ($sums === null) {
            return false;
        }

        $prefix = $base.'wp-content/plugins/'.$slug.'/';
        foreach ($current->files as $path => [$size, $mtime, $md5]) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }

            $relative = substr($path, strlen($prefix));
            if (isset($sums[$relative])) {
                if ($md5 === null) {
                    // Not code: images, css and fonts cannot run, so a
                    // mismatch there is not worth a finding.
                    $this->clean[$path] = true;
                } elseif (in_array($md5, $sums[$relative], true)) {
                    $this->clean[$path] = true;
                } else {
                    $this->add('high', 'plugin_modified', $path, __('Differs from :plugin :version on WordPress.org.', ['plugin' => $slug, 'version' => $version]), [], $md5);
                }
            } elseif ($this->isPhp($path)) {
                $this->add('medium', 'plugin_unknown', $path, __('Not part of :plugin :version on WordPress.org.', ['plugin' => $slug, 'version' => $version]), [], $md5);
            }
        }

        return true;
    }

    private function scanFiles(string $root, Manifest $current): int
    {
        $rules = Signatures::rules();
        $scanned = 0;

        foreach ($current->files as $path => [$size, $mtime, $md5]) {
            if (isset($this->clean[$path])) {
                continue;
            }

            $name = strtolower(basename($path));
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($reason = Signatures::suspiciousName($path)) {
                $this->add('high', 'suspicious_file', $path, __($reason), [], $md5);
            }

            if (self::inUploads($path) && $this->isPhp($path)) {
                // Themes and plugins drop empty or comment-only index.php
                // files into their upload folders so the folder cannot be
                // listed. Without code they cannot do anything.
                $harmless = $size <= 65536 && self::hasNoCode((string) @file_get_contents($root.'/'.$path));
                if (! $harmless) {
                    $this->add('high', 'php_in_uploads', $path, __('PHP has no business in the uploads folder.'), [], $md5);
                }
            }

            if ($name === '.htaccess' || $name === '.user.ini') {
                $contents = (string) @file_get_contents($root.'/'.$path);
                foreach (Signatures::htaccess($path, $contents) as $hit) {
                    $this->add($hit['severity'], 'htaccess', $path, __($hit['label']), ['rule' => $hit['id']], $md5);
                }
                $scanned++;

                continue;
            }

            if ($md5 === null || $size > self::MAX_SCAN_BYTES || $size === 0) {
                continue;
            }

            $applicable = array_filter($rules, fn (array $rule) => in_array($ext, $rule['ext'], true));
            if ($applicable === []) {
                continue;
            }

            $contents = @file_get_contents($root.'/'.$path);
            if ($contents === false) {
                continue;
            }
            $scanned++;

            // Comments never run; an example in a docblock is not malware.
            // Line numbers stay right because comments keep their newlines.
            if ($this->isPhp($path)) {
                $contents = self::withoutComments($contents);
            }

            foreach ($applicable as $rule) {
                if (preg_match($rule['regex'], $contents, $m, PREG_OFFSET_CAPTURE) === 1) {
                    $line = substr_count($contents, "\n", 0, (int) $m[0][1]) + 1;
                    $this->add($rule['severity'], 'malware_pattern', $path, __($rule['label']), [
                        'rule' => $rule['id'],
                        'line' => $line,
                        'excerpt' => mb_substr(preg_replace('/\s+/', ' ', (string) $m[0][0]) ?? '', 0, 160),
                    ], $md5.'|'.$rule['id']);
                }
            }
        }

        return $scanned;
    }

    /** @return array{added: int, changed: int, removed: int} */
    private function reportChanges(Manifest $current, Manifest $previous): array
    {
        $diff = $current->diff($previous);

        foreach (['added' => 'new_code', 'changed' => 'changed_code'] as $kind => $type) {
            foreach ($diff[$kind] as $path) {
                if (isset($this->clean[$path]) || ! $this->isPhp($path) || self::inUploads($path)) {
                    continue;
                }
                $this->add('low', $type, $path, $kind === 'added'
                    ? __('New PHP file since the previous backup, not verified against WordPress.org.')
                    : __('PHP file changed since the previous backup, not verified against WordPress.org.'), [], $current->md5($path));
            }
        }

        return [
            'added' => count($diff['added']),
            'changed' => count($diff['changed']),
            'removed' => count($diff['removed']),
        ];
    }

    /**
     * One finding per plugin, theme or WordPress version: "8 known
     * vulnerabilities, update to 2.26.16.0", with every hole in the
     * details. Holes that affect every version and have no fix are kept
     * apart as information: there is nothing to do about them.
     *
     * @param  array<string, mixed>  $inventory
     */
    private function reportVulnerabilities(array $inventory, string $prefix = ''): void
    {
        if (! $this->wordfence->configured()) {
            return;
        }

        $items = [];
        if ($version = $inventory['core']['version'] ?? null) {
            $items[] = ['core', 'wordpress', $version, 'WordPress', $prefix ?: null];
        }
        foreach ($inventory['plugins'] ?? [] as $slug => $p) {
            $items[] = ['plugin', (string) $slug, $p['version'] ?? null, $p['name'] ?? $slug, $prefix.'wp-content/plugins/'.$slug];
        }
        foreach ($inventory['themes'] ?? [] as $slug => $t) {
            $items[] = ['theme', (string) $slug, $t['version'] ?? null, $t['name'] ?? $slug, $prefix.'wp-content/themes/'.$slug];
        }

        foreach ($items as [$type, $slug, $version, $name, $path]) {
            $fixable = [];
            $unfixable = [];

            foreach ($this->wordfence->lookup($type, $slug, $version) as $vuln) {
                $entry = [
                    'id' => (string) $vuln['id'],
                    'title' => (string) ($vuln['title'] ?: ($vuln['cve'] ?? $vuln['id'])),
                    'severity' => VulnerabilitySeverity::of($vuln),
                    'cve' => $vuln['cve'] ?? null,
                    'cvss' => $vuln['score'] ?? null,
                    'fixed_in' => self::firstFixAfter((string) $version, $vuln['patched'] ?? []),
                    'url' => WordfenceFeed::link((string) $vuln['id']),
                ];

                if ($entry['fixed_in'] === null && self::affectsAllVersions($vuln)) {
                    $unfixable[] = $entry;
                } else {
                    $fixable[] = $entry;
                }
            }

            if ($fixable !== []) {
                usort($fixable, fn ($a, $b) => self::rank($b['severity']) <=> self::rank($a['severity']));
                $worst = $fixable[0]['severity'];
                $fixes = array_filter(array_column($fixable, 'fixed_in'));
                usort($fixes, 'version_compare');
                $target = $fixes === [] ? null : end($fixes);
                $open = count(array_filter($fixable, fn ($v) => $v['fixed_in'] === null));

                $message = trans_choice(':name :version: :count known vulnerability|:name :version: :count known vulnerabilities', count($fixable), [
                    'name' => $name,
                    'version' => $version,
                    'count' => count($fixable),
                ]).' — '.($target
                    ? __('update to :version or later', ['version' => $target])
                    : __('no fix yet'))
                    .($target && $open > 0 ? ' ('.__(':count without a fix yet', ['count' => $open]).')' : '');

                $ids = array_column($fixable, 'id');
                sort($ids);
                $this->add($worst, 'vulnerable', $path, $message, [
                    'component' => $type,
                    'slug' => $slug,
                    'name' => $name,
                    'version' => $version,
                    'update_to' => $target,
                    'vulnerabilities' => $fixable,
                    'source' => 'Wordfence Intelligence',
                ], $type.'|'.$slug.'|'.$version.'|'.md5(implode(',', $ids)));
            }

            if ($unfixable !== []) {
                $ids = array_column($unfixable, 'id');
                sort($ids);
                $this->add('info', 'vulnerable', $path, trans_choice(':name: :count known issue in every version, without a fix|:name: :count known issues in every version, without a fix', count($unfixable), [
                    'name' => $name,
                    'count' => count($unfixable),
                ]), [
                    'component' => $type,
                    'slug' => $slug,
                    'name' => $name,
                    'version' => $version,
                    'vulnerabilities' => $unfixable,
                    'source' => 'Wordfence Intelligence',
                ], $type.'|'.$slug.'|all|'.md5(implode(',', $ids)));
            }
        }
    }

    /**
     * The lowest patched version above the installed one. The feed lists
     * a fix per release line ("6.8.12, 6.9.11, 7.1.4"); the one that
     * matters is the first that is newer than what runs.
     *
     * @param  list<string>  $patched
     */
    public static function firstFixAfter(string $installed, array $patched): ?string
    {
        $newer = array_values(array_filter($patched, fn ($v) => $v !== '' && version_compare($v, $installed, '>')));
        if ($newer === []) {
            return null;
        }
        usort($newer, 'version_compare');

        // Prefer a fix on the same major.minor line when there is one.
        $line = implode('.', array_slice(explode('.', $installed), 0, 2)).'.';
        foreach ($newer as $v) {
            if (str_starts_with($v, $line)) {
                return $v;
            }
        }

        return $newer[0];
    }

    /** @param array<string, mixed> $vuln */
    private static function affectsAllVersions(array $vuln): bool
    {
        if (stripos((string) ($vuln['title'] ?? ''), 'all known versions') !== false) {
            return true;
        }

        foreach ($vuln['ranges'] ?? [] as [$from, , $to]) {
            if (in_array($from, ['*', ''], true) && in_array($to, ['*', ''], true)) {
                return true;
            }
        }

        return false;
    }

    private static function rank(string $severity): int
    {
        return ['critical' => 5, 'high' => 4, 'medium' => 3, 'low' => 2, 'info' => 1][$severity] ?? 0;
    }

    /** Uploads of the site or of a WordPress in a subfolder. */
    private static function inUploads(string $path): bool
    {
        return str_starts_with($path, 'wp-content/uploads/') || str_contains($path, '/wp-content/uploads/');
    }

    /**
     * PHP source with comments blanked out. Each comment is replaced by
     * its own newlines, so a match still reports the right line.
     */
    public static function withoutComments(string $contents): string
    {
        try {
            $tokens = token_get_all($contents);
        } catch (Throwable) {
            return $contents;
        }

        $out = '';
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= str_repeat("\n", substr_count($token[1], "\n"));
            } else {
                $out .= is_array($token) ? $token[1] : $token;
            }
        }

        return $out;
    }

    /**
     * True when a PHP file holds nothing that runs: empty, or only the
     * opening tag, comments and whitespace ("Silence is golden").
     */
    public static function hasNoCode(string $contents): bool
    {
        if (trim($contents) === '') {
            return true;
        }

        foreach (token_get_all($contents) as $token) {
            if (! is_array($token)) {
                return false; // any ; ( { and friends is code
            }

            [$id, $text] = $token;
            $ignorable = in_array($id, [T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)
                || ($id === T_INLINE_HTML && trim($text) === '');

            if (! $ignorable) {
                return false;
            }
        }

        return true;
    }

    private function isPhp(string $path): bool
    {
        return (bool) preg_match('/\.(?:php\d?|phtml|phar|pht|inc|suspected)$/i', $path);
    }

    /** @param array<string, mixed> $details */
    private function add(string $severity, string $type, ?string $path, string $message, array $details = [], ?string $basis = null): void
    {
        $this->perType[$type] = ($this->perType[$type] ?? 0) + 1;
        if ($this->perType[$type] > self::MAX_PER_TYPE && ! in_array($severity, ['critical', 'high'], true)) {
            $this->overflow[$type] = ($this->overflow[$type] ?? 0) + 1;

            return;
        }

        $this->findings[] = [
            'severity' => $severity,
            'type' => $type,
            'path' => $path,
            'message' => $message,
            'details' => $details ?: null,
            'basis' => $basis,
        ];
    }
}
