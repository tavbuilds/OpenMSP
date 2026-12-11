<?php

namespace App\Backups;

/**
 * Exclusion rules in rclone's glob syntax, relative to the WordPress folder.
 *
 *   *        anything except a slash
 *   **       anything, slashes included
 *   ?        one character except a slash
 *   {a,b}    a or b
 *   /x       only at the top; without the slash it matches at any depth
 *   dir/     shorthand for dir/**
 *
 * The same rules filter the download (rclone), the hash list on the server
 * (agent, as regular expressions) and the scan (here).
 */
final class ExcludeRules
{
    /** @var list<string> */
    private array $patterns;

    /** @var list<string>|null */
    private ?array $regexes = null;

    /** @param list<string> $patterns */
    public function __construct(array $patterns)
    {
        $this->patterns = array_values(array_map(
            fn (string $p) => str_ends_with($p, '/') ? $p.'**' : $p,
            array_filter(array_map('trim', $patterns), fn (string $p) => $p !== '' && ! str_starts_with($p, '#')),
        ));
    }

    /** @return list<string> */
    public function patterns(): array
    {
        return $this->patterns;
    }

    /** Content for rclone --filter-from. */
    public function rcloneFilter(): string
    {
        return implode("\n", array_map(fn (string $p) => '- '.$p, $this->patterns))."\n";
    }

    /** @return list<string> */
    public function regexes(): array
    {
        return $this->regexes ??= array_map(fn (string $p) => self::toRegex($p), $this->patterns);
    }

    public function excludes(string $relativePath): bool
    {
        $path = ltrim(str_replace('\\', '/', $relativePath), '/');
        foreach ($this->regexes() as $regex) {
            if (preg_match($regex, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function toRegex(string $pattern): string
    {
        $anchored = str_starts_with($pattern, '/');
        $pattern = ltrim($pattern, '/');
        $out = '';
        $len = strlen($pattern);
        $inBrace = false;

        for ($i = 0; $i < $len; $i++) {
            $c = $pattern[$i];
            if ($c === '*') {
                if (($pattern[$i + 1] ?? '') === '*') {
                    $out .= '.*';
                    $i++;
                } else {
                    $out .= '[^/]*';
                }
            } elseif ($c === '?') {
                $out .= '[^/]';
            } elseif ($c === '{') {
                $inBrace = true;
                $out .= '(?:';
            } elseif ($c === '}' && $inBrace) {
                $inBrace = false;
                $out .= ')';
            } elseif ($c === ',' && $inBrace) {
                $out .= '|';
            } elseif ($c === '[') {
                $end = strpos($pattern, ']', $i + 1);
                if ($end === false) {
                    $out .= '\\[';
                } else {
                    $out .= '['.str_replace(['\\', '/'], ['\\\\', ''], substr($pattern, $i + 1, $end - $i - 1)).']';
                    $i = $end;
                }
            } elseif ($c === '\\' && $i + 1 < $len) {
                $out .= preg_quote($pattern[++$i], '#');
            } else {
                $out .= preg_quote($c, '#');
            }
        }

        return '#'.($anchored ? '^' : '(?:^|/)').$out.'$#';
    }
}
