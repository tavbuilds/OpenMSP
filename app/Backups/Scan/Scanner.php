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

        try {
            $summary['core_verified'] = $this->verifyCore($root, $current, $rules, $inventory);
        } catch (Throwable $e) {
            $this->add('info', 'scan_error', null, __('WordPress core could not be checked: :error', ['error' => $e->getMessage()]));
        }

        foreach ($inventory['plugins'] ?? [] as $slug => $plugin) {
            try {
                if ($this->verifyPlugin($root, $current, (string) $slug, $plugin['version'] ?? null)) {
                    $summary['plugins_verified'][] = $slug;
                } else {
                    $summary['plugins_unverified'][] = $slug;
                }
            } catch (Throwable) {
                $summary['plugins_unverified'][] = $slug;
            }
        }

        $summary['files_scanned'] = $this->scanFiles($root, $current);

        if ($previous !== null && $previous->count() > 0) {
            $summary['changes'] = $this->reportChanges($current, $previous);
        }

        $this->reportVulnerabilities($inventory);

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

    /** @param array<string, mixed> $inventory */
    private function verifyCore(string $root, Manifest $current, ExcludeRules $rules, array $inventory): bool
    {
        $version = $inventory['core']['version'] ?? null;
        if (! $version) {
            $this->add('medium', 'scan_error', null, __('No WordPress version found (wp-includes/version.php).'));

            return false;
        }

        $sums = $this->checksums->core($version, $inventory['core']['locale'] ?? null);
        if ($sums === null) {
            $this->add('info', 'scan_error', null, __('WordPress.org has no checksums for WordPress :version.', ['version' => $version]));

            return false;
        }

        $missing = [];
        foreach ($sums as $path => $md5) {
            if (str_starts_with($path, 'wp-content/') || $rules->excludes($path)) {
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
            $this->add('low', 'core_missing', null, __(':count WordPress core file(s) are missing.', ['count' => count($missing)]), [
                'files' => array_slice($missing, 0, 50),
            ], md5(implode('|', $missing)));
        }

        foreach (array_keys($current->files) as $path) {
            if ((str_starts_with($path, 'wp-admin/') || str_starts_with($path, 'wp-includes/'))
                && ! isset($sums[$path])
                && Manifest::isCode($path)) {
                $this->add('medium', 'core_unknown', $path, __('This file is not part of WordPress :version.', ['version' => $version]), [], $current->md5($path));
            }

            // Loose PHP files next to WordPress itself.
            if (! str_contains($path, '/') && ! isset($sums[$path]) && $this->isPhp($path)
                && ! in_array($path, ['wp-config.php', 'wp-config-backup.php'], true)) {
                $this->add('medium', 'core_unknown', $path, __('PHP file in the WordPress folder that is not part of WordPress.'), [], $current->md5($path));
            }
        }

        return true;
    }

    private function verifyPlugin(string $root, Manifest $current, string $slug, ?string $version): bool
    {
        if ($version === null || ! is_dir($root.'/wp-content/plugins/'.$slug)) {
            return false;
        }

        $sums = $this->checksums->plugin($slug, $version);
        if ($sums === null) {
            return false;
        }

        $prefix = 'wp-content/plugins/'.$slug.'/';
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

            if (str_starts_with($path, 'wp-content/uploads/') && $this->isPhp($path)) {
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
                if (isset($this->clean[$path]) || ! $this->isPhp($path) || str_starts_with($path, 'wp-content/uploads/')) {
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

    /** @param array<string, mixed> $inventory */
    private function reportVulnerabilities(array $inventory): void
    {
        if (! $this->wordfence->configured()) {
            return;
        }

        $items = [];
        if ($version = $inventory['core']['version'] ?? null) {
            $items[] = ['core', 'wordpress', $version, 'WordPress', null];
        }
        foreach ($inventory['plugins'] ?? [] as $slug => $p) {
            $items[] = ['plugin', (string) $slug, $p['version'] ?? null, $p['name'] ?? $slug, 'wp-content/plugins/'.$slug];
        }
        foreach ($inventory['themes'] ?? [] as $slug => $t) {
            $items[] = ['theme', (string) $slug, $t['version'] ?? null, $t['name'] ?? $slug, 'wp-content/themes/'.$slug];
        }

        foreach ($items as [$type, $slug, $version, $name, $path]) {
            foreach ($this->wordfence->lookup($type, $slug, $version) as $vuln) {
                $severity = match (strtolower((string) ($vuln['rating'] ?? ''))) {
                    'critical' => 'critical',
                    'high' => 'high',
                    'medium' => 'medium',
                    'low', 'none' => 'low',
                    default => 'medium',
                };
                $fixed = $vuln['patched'] !== [] ? implode(', ', $vuln['patched']) : null;

                $this->add($severity, 'vulnerable', $path, trim(($name.' '.$version).': '.($vuln['title'] ?: ($vuln['cve'] ?? $vuln['id']))
                    .($fixed ? ' — '.__('fixed in :version', ['version' => $fixed]) : ' — '.__('no fix yet'))), [
                        'component' => $type,
                        'slug' => $slug,
                        'version' => $version,
                        'cve' => $vuln['cve'],
                        'cvss' => $vuln['score'],
                        'patched' => $vuln['patched'],
                        'url' => WordfenceFeed::link((string) $vuln['id']),
                        'source' => 'Wordfence Intelligence',
                    ], $vuln['id'].'|'.$version);
            }
        }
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
