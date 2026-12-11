<?php

namespace App\Backups\Scan;

/**
 * Patterns for code that almost never has an innocent reason to exist in a
 * WordPress site: web shells, request data fed to eval or a shell, and the
 * obfuscation that usually wraps them.
 *
 * Files that match WordPress.org's checksums are never pattern-scanned, so
 * these only run on code nobody else vouches for.
 */
final class Signatures
{
    /**
     * @return list<array{id: string, severity: string, label: string, regex: string, ext: list<string>}>
     */
    public static function rules(): array
    {
        $php = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'inc', 'suspected', 'ico'];
        $js = ['js', 'html', 'htm', 'php', 'phtml'];

        return [
            [
                'id' => 'webshell',
                'severity' => 'critical',
                'label' => 'Known web shell',
                'regex' => '/FilesMan|WSOsetcookie|wso_version|b374k|r57shell|c99shell|IndoXploit|Mister\s*Spy|AnonymousFox|ALFA_DATA|alfacgiapi|\$auth_pass\s*=\s*["\'][a-f0-9]{32}["\']/i',
                'ext' => $php,
            ],
            [
                'id' => 'wp_vcd',
                'severity' => 'critical',
                'label' => 'WP-VCD malware',
                'regex' => '/wp-vcd\.php|wp-tmp\.php|class\.theme-modules\.php|tmpcontentx|div_code_name/i',
                'ext' => $php,
            ],
            [
                'id' => 'eval_request',
                'severity' => 'critical',
                'label' => 'Request data passed to eval/assert',
                'regex' => '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:stripslashes\s*\(\s*)?(?:base64_decode\s*\(\s*)?\$_(?:GET|POST|REQUEST|COOKIE|SERVER)\b/i',
                'ext' => $php,
            ],
            [
                'id' => 'eval_decode',
                'severity' => 'critical',
                'label' => 'Decoded data passed to eval',
                'regex' => '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|convert_uudecode|rawurldecode)\s*\(/i',
                'ext' => $php,
            ],
            [
                'id' => 'exec_request',
                'severity' => 'critical',
                'label' => 'Request data passed to a shell command',
                'regex' => '/\b(?:system|shell_exec|passthru|exec|popen|proc_open|pcntl_exec)\s*\(\s*(?:@\s*)?(?:base64_decode\s*\(\s*)?\$_(?:GET|POST|REQUEST|COOKIE)\b/i',
                'ext' => $php,
            ],
            [
                'id' => 'request_as_function',
                'severity' => 'critical',
                'label' => 'Request data called as a function',
                'regex' => '/\$_(?:GET|POST|REQUEST|COOKIE)\s*\[\s*[^\]]+\]\s*\(/',
                'ext' => $php,
            ],
            [
                'id' => 'preg_replace_eval',
                'severity' => 'high',
                'label' => 'preg_replace with the /e modifier',
                'regex' => '/preg_replace\s*\(\s*(["\'])([^\w\s\\\\]).*?\2[imsxuADSUXJ]*e[imsxuADSUXJ]*\1\s*,/',
                'ext' => $php,
            ],
            [
                'id' => 'create_function_request',
                'severity' => 'high',
                'label' => 'create_function with request data',
                'regex' => '/create_function\s*\([^;]{0,200}\$_(?:GET|POST|REQUEST|COOKIE)/i',
                'ext' => $php,
            ],
            [
                'id' => 'upload_backdoor',
                'severity' => 'high',
                'label' => 'Uploads a file to a path taken from the request',
                'regex' => '/move_uploaded_file\s*\(\s*\$_FILES\s*\[[^\]]+\]\s*\[\s*["\']tmp_name["\']\s*\]\s*,\s*\$_(?:GET|POST|REQUEST)/i',
                'ext' => $php,
            ],
            [
                'id' => 'remote_include',
                'severity' => 'high',
                'label' => 'Includes PHP from a URL',
                'regex' => '/\b(?:include|require)(?:_once)?\s*\(?\s*["\']https?:\/\//i',
                'ext' => $php,
            ],
            [
                'id' => 'prepend_ini',
                'severity' => 'high',
                'label' => 'Sets auto_prepend_file from PHP',
                'regex' => '/ini_set\s*\(\s*["\']auto_(?:prepend|append)_file/i',
                'ext' => $php,
            ],
            [
                'id' => 'chr_chain',
                'severity' => 'high',
                'label' => 'Code built from character codes',
                'regex' => '/(?:chr\s*\(\s*\d+\s*\)\s*\.\s*){12,}/i',
                'ext' => $php,
            ],
            [
                'id' => 'goto_maze',
                'severity' => 'high',
                'label' => 'goto-obfuscated code',
                'regex' => '/(?:goto\s+[A-Za-z0-9_]+\s*;\s*[A-Za-z0-9_]+\s*:\s*){15,}/',
                'ext' => $php,
            ],
            [
                'id' => 'hex_strings',
                'severity' => 'low',
                'label' => 'Long hex-escaped string',
                'regex' => '/(?:\\\\x[0-9a-f]{2}){40,}/i',
                'ext' => $php,
            ],
            [
                'id' => 'long_base64',
                'severity' => 'low',
                'label' => 'Very long base64 string',
                'regex' => '/["\'][A-Za-z0-9+\/]{3000,}={0,2}["\']/',
                'ext' => $php,
            ],
            [
                'id' => 'php_in_ico',
                'severity' => 'critical',
                'label' => 'PHP code hidden in an icon file',
                'regex' => '/<\?php|\beval\s*\(|base64_decode\s*\(/i',
                'ext' => ['ico'],
            ],
            [
                'id' => 'js_injection',
                'severity' => 'high',
                'label' => 'Injected JavaScript loader',
                'regex' => '/eval\s*\(\s*String\.fromCharCode|document\.write\s*\(\s*unescape\s*\(|String\.fromCharCode\s*\((?:\s*\d+\s*,){60,}|\bvar\s+_0x[a-f0-9]{4,}\s*=\s*\[(?:[^\]]*(?:createElement|atob))/i',
                'ext' => $js,
            ],
        ];
    }

    /**
     * File names that WordPress malware uses again and again.
     */
    public static function suspiciousName(string $path): ?string
    {
        $name = strtolower(basename($path));

        if (preg_match('/^(?:wp-vcd|wp-tmp|wp-feed|wp-cd|class\.wp|adminer|wso|wso2|c99|r57|b374k|alfa|alfanew|marijuana|mini|minishell|shell|cmd|up|uploader|xleet|leaf|leafmailer|mailer|0x|1337)\.php$/', $name)) {
            return 'Known malware file name';
        }

        // A picture or document that is really PHP. Not ".zip.php": plugins
        // name their zip helper classes like that (class.u.zip.php).
        if (preg_match('/\.(?:jpe?g|png|gif|webp|bmp|ico|svg|txt|pdf|docx?|xlsx?)\.php\d?$/', $name)) {
            return 'Double extension';
        }

        if (preg_match('/^\.[^.]+\.(?:php\d?|phtml|ico)$/', $name) && ! in_array($name, ['.user.ini'], true)) {
            return 'Hidden code file';
        }

        if (str_ends_with($name, '.suspected')) {
            return 'File renamed by a host malware scanner';
        }

        return null;
    }

    /**
     * Firewalls that load themselves through auto_prepend_file. Lines that
     * mention them are left alone.
     *
     * @var list<string>
     */
    public const PREPEND_ALLOWLIST = [
        'wordfence-waf.php',
        'aios-bootstrap.php',
        'malcare-waf.php',
        'ninjafirewall',
        'bv-firewall',
        'sucuri',
        'wp-content/nfwlog',
    ];

    /**
     * @return list<array{id: string, severity: string, label: string}>
     */
    public static function htaccess(string $path, string $contents): array
    {
        $hits = [];
        $inUploads = str_starts_with($path, 'wp-content/uploads/');

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $allowed = false;
            foreach (self::PREPEND_ALLOWLIST as $ok) {
                if (stripos($line, $ok) !== false) {
                    $allowed = true;
                }
            }

            if (! $allowed && preg_match('/auto_(?:prepend|append)_file/i', $line)) {
                $hits['prepend'] = ['id' => 'prepend', 'severity' => 'high', 'label' => 'Loads a PHP file before every request'];
            }

            if ($inUploads && preg_match('/(?:AddHandler|SetHandler|AddType)\s.*(?:php|x-httpd)/i', $line)) {
                $hits['uploads_php'] = ['id' => 'uploads_php', 'severity' => 'high', 'label' => 'Makes files in uploads run as PHP'];
            }
        }

        if (preg_match('/RewriteCond\s+%\{HTTP_(?:REFERER|USER_AGENT)\}[^\n]*(?:google|bing|yahoo|yandex|baidu)[^\n]*\n(?:\s*RewriteCond[^\n]*\n)*\s*RewriteRule\s+\S+\s+https?:\/\//i', $contents)) {
            $hits['seo_redirect'] = ['id' => 'seo_redirect', 'severity' => 'medium', 'label' => 'Redirects search engine visitors to another site'];
        }

        return array_values($hits);
    }
}
