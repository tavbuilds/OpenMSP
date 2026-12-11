<?php

namespace App\Backups;

/**
 * Reads the database settings out of wp-config.php without running it.
 *
 * Running it would mean booting WordPress with the customer's code; a
 * regular expression over the text is enough for the constants WordPress
 * itself needs to be plain literals anyway.
 */
final class WpConfig
{
    /**
     * @return array{db_name: ?string, db_user: ?string, db_password: ?string, db_host: ?string, table_prefix: ?string, charset: ?string}
     */
    public static function parse(string $contents): array
    {
        // Comments out of the way first, so a commented-out define() from an
        // old setup does not win.
        $code = preg_replace('#/\*.*?\*/#s', '', $contents) ?? $contents;
        $code = preg_replace('#^\s*(//|\#).*$#m', '', $code) ?? $code;

        return [
            'db_name' => self::constant($code, 'DB_NAME'),
            'db_user' => self::constant($code, 'DB_USER'),
            'db_password' => self::constant($code, 'DB_PASSWORD'),
            'db_host' => self::constant($code, 'DB_HOST'),
            'table_prefix' => self::prefix($code),
            'charset' => self::constant($code, 'DB_CHARSET'),
        ];
    }

    private static function constant(string $code, string $name): ?string
    {
        $pattern = '/define\s*\(\s*([\'"])'.preg_quote($name, '/').'\1\s*,\s*(?:([\'"])((?:\\\\.|(?!\2).)*)\2|(true|false|\d+))\s*\)/si';
        if (preg_match($pattern, $code, $m) !== 1) {
            return null;
        }

        if (isset($m[4]) && $m[4] !== '') {
            return $m[4];
        }

        return self::unescape($m[3], $m[2]);
    }

    private static function prefix(string $code): ?string
    {
        if (preg_match('/\$table_prefix\s*=\s*([\'"])((?:\\\\.|(?!\1).)*)\1\s*;/s', $code, $m) !== 1) {
            return null;
        }

        return self::unescape($m[2], $m[1]);
    }

    private static function unescape(string $value, string $quote): string
    {
        if ($quote === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $value);
        }

        return stripcslashes($value);
    }

    /**
     * DB_HOST may carry a port or a socket: "localhost:3307",
     * "localhost:/tmp/mysql.sock", "[::1]:3306".
     *
     * @return array{host: string, port: ?int, socket: ?string}
     */
    public static function splitHost(?string $value): array
    {
        $value = trim((string) $value) ?: 'localhost';
        $port = null;
        $socket = null;

        if (preg_match('/^\[(.+)\](?::(\d+))?$/', $value, $m) === 1) {
            return ['host' => $m[1], 'port' => isset($m[2]) ? (int) $m[2] : null, 'socket' => null];
        }

        if (substr_count($value, ':') === 1) {
            [$host, $rest] = explode(':', $value, 2);
            if (ctype_digit($rest)) {
                $port = (int) $rest;
            } elseif ($rest !== '') {
                $socket = $rest;
            }
            $value = $host;
        }

        return ['host' => $value, 'port' => $port, 'socket' => $socket];
    }
}
