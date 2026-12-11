<?php

namespace App\Backups;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Size, mtime and (for code files) md5 of every file in the local mirror.
 *
 * Kept next to the mirror between runs: an md5 is only computed again for
 * a file whose size or mtime moved, and the previous run's copy is what
 * "changed since the last backup" is measured against.
 */
final class Manifest
{
    /** @var list<string> */
    public const CODE_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'inc',
        'js', 'htaccess', 'ini', 'html', 'htm', 'svg', 'ico', 'suspected',
    ];

    /** @param array<string, array{0: int, 1: int, 2: ?string}> $files */
    public function __construct(public array $files = []) {}

    public static function isCode(string $path): bool
    {
        $name = strtolower(basename($path));
        if ($name === '.htaccess' || $name === '.user.ini') {
            return true;
        }

        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::CODE_EXTENSIONS, true);
    }

    public static function load(string $file): self
    {
        if (! is_file($file)) {
            return new self;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return new self(is_array($data) ? $data : []);
    }

    public function save(string $file): void
    {
        file_put_contents($file, json_encode($this->files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function build(string $dir, ?self $cache = null): self
    {
        $files = [];
        if (! is_dir($dir)) {
            return new self;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }

            $path = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($dir))), '/');
            $size = (int) $file->getSize();
            $mtime = (int) $file->getMTime();
            $md5 = null;

            if (self::isCode($path)) {
                $cached = $cache?->files[$path] ?? null;
                $md5 = $cached && $cached[0] === $size && $cached[1] === $mtime && $cached[2]
                    ? $cached[2]
                    : (md5_file($file->getPathname()) ?: null);
            }

            $files[$path] = [$size, $mtime, $md5];
        }

        ksort($files);

        return new self($files);
    }

    public function count(): int
    {
        return count($this->files);
    }

    public function bytes(): int
    {
        return array_sum(array_map(fn (array $f) => $f[0], $this->files));
    }

    public function md5(string $path): ?string
    {
        return $this->files[$path][2] ?? null;
    }

    public function has(string $path): bool
    {
        return isset($this->files[$path]);
    }

    /**
     * @return array{added: list<string>, changed: list<string>, removed: list<string>}
     */
    public function diff(self $previous): array
    {
        $added = [];
        $changed = [];
        foreach ($this->files as $path => [$size, $mtime, $md5]) {
            $old = $previous->files[$path] ?? null;
            if ($old === null) {
                $added[] = $path;
            } elseif ($old[0] !== $size || ($md5 !== null && $old[2] !== null ? $old[2] !== $md5 : $old[1] !== $mtime)) {
                $changed[] = $path;
            }
        }

        $removed = array_values(array_diff(array_keys($previous->files), array_keys($this->files)));

        return ['added' => $added, 'changed' => $changed, 'removed' => $removed];
    }
}
