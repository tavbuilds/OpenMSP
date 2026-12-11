<?php

namespace Tests\Unit;

use App\Backups\ExcludeRules;
use App\Backups\Manifest;
use App\Backups\Scan\Scanner;
use App\Backups\Scan\Signatures;
use App\Backups\Scan\VulnerabilitySeverity;
use App\Backups\Scan\WordfenceFeed;
use App\Backups\Shell;
use App\Backups\WpConfig;
use PHPUnit\Framework\TestCase;

class BackupHelpersTest extends TestCase
{
    public function test_exclude_rules_follow_rclone_globs(): void
    {
        $rules = new ExcludeRules([
            'wp-content/cache/**',
            '/error_log',
            '*.log',
            'wp-content/uploads/backwpup*/',
            '# a note',
            '',
        ]);

        $this->assertTrue($rules->excludes('wp-content/cache/page/index.html'));
        $this->assertTrue($rules->excludes('error_log'));
        $this->assertFalse($rules->excludes('wp-admin/error_log'), 'a leading slash anchors at the top');
        $this->assertTrue($rules->excludes('wp-content/debug.log'));
        $this->assertTrue($rules->excludes('wp-content/uploads/backwpup-abc/x.zip'));
        $this->assertFalse($rules->excludes('wp-content/uploads/2026/12/photo.jpg'));
        $this->assertCount(4, $rules->patterns());
        $this->assertStringContainsString("- wp-content/uploads/backwpup*/**\n", $rules->rcloneFilter());
    }

    public function test_wp_config_is_read_without_running_it(): void
    {
        $config = <<<'PHP'
        <?php
        // define('DB_NAME', 'old_db');
        define( 'DB_NAME', 'shop_db' );
        define("DB_USER", "shop_user");
        define('DB_PASSWORD', 'p\'a"ss;word');
        define('DB_HOST', 'localhost:3307');
        /* define('DB_HOST', 'nope'); */
        $table_prefix = 'wp7_';
        PHP;

        $parsed = WpConfig::parse($config);

        $this->assertSame('shop_db', $parsed['db_name']);
        $this->assertSame('shop_user', $parsed['db_user']);
        $this->assertSame('p\'a"ss;word', $parsed['db_password']);
        $this->assertSame('localhost:3307', $parsed['db_host']);
        $this->assertSame('wp7_', $parsed['table_prefix']);

        $this->assertSame(['host' => 'localhost', 'port' => 3307, 'socket' => null], WpConfig::splitHost('localhost:3307'));
        $this->assertSame(['host' => 'localhost', 'port' => null, 'socket' => '/tmp/mysql.sock'], WpConfig::splitHost('localhost:/tmp/mysql.sock'));
        $this->assertSame(['host' => '::1', 'port' => 3306, 'socket' => null], WpConfig::splitHost('[::1]:3306'));
    }

    public function test_wordfence_version_ranges(): void
    {
        $this->assertTrue(WordfenceFeed::inRange('1.2.3', '*', true, '1.2.3', true));
        $this->assertFalse(WordfenceFeed::inRange('1.2.3', '*', true, '1.2.3', false));
        $this->assertTrue(WordfenceFeed::inRange('2.0', '1.0', true, '*', true));
        $this->assertFalse(WordfenceFeed::inRange('0.9', '1.0', true, '2.0', true));
        $this->assertFalse(WordfenceFeed::inRange('1.0', '1.0', false, '2.0', true));
    }

    public function test_manifest_diff_uses_hashes_for_code_and_dates_for_the_rest(): void
    {
        $old = new Manifest([
            'a.php' => [10, 100, 'aaa'],
            'b.php' => [10, 100, 'bbb'],
            'img.jpg' => [500, 100, null],
            'gone.php' => [1, 1, 'ggg'],
        ]);
        $new = new Manifest([
            'a.php' => [10, 200, 'aaa'],   // touched, same content
            'b.php' => [10, 100, 'BBB'],   // same size and date, other content
            'img.jpg' => [500, 200, null], // new date
            'new.php' => [3, 3, 'nnn'],
        ]);

        $diff = $new->diff($old);

        $this->assertSame(['new.php'], $diff['added']);
        $this->assertSame(['b.php', 'img.jpg'], $diff['changed']);
        $this->assertSame(['gone.php'], $diff['removed']);
    }

    public function test_signatures_flag_malware_and_leave_firewalls_alone(): void
    {
        $this->assertNotNull(Signatures::suspiciousName('wp-content/uploads/2026/photo.jpg.php'));
        $this->assertNotNull(Signatures::suspiciousName('wp-includes/.a1b2c3.ico'));
        $this->assertNull(Signatures::suspiciousName('wp-content/plugins/akismet/akismet.php'));

        $this->assertSame([], Signatures::htaccess('.user.ini', "auto_prepend_file = '/home/x/public_html/wordfence-waf.php'"));
        $this->assertSame('prepend', Signatures::htaccess('.htaccess', 'php_value auto_prepend_file /tmp/x.php')[0]['id']);
        $this->assertSame('uploads_php', Signatures::htaccess('wp-content/uploads/.htaccess', 'AddHandler application/x-httpd-php .jpg')[0]['id']);

        $evil = '<?php @eval(base64_decode($_POST["x"]));';
        $hits = array_filter(Signatures::rules(), fn ($r) => in_array('php', $r['ext'], true) && preg_match($r['regex'], $evil));
        $this->assertNotEmpty($hits);

        $clean = "<?php\nfunction hello() { return esc_html__( 'Hello', 'x' ); }\n";
        $hits = array_filter(Signatures::rules(), fn ($r) => in_array('php', $r['ext'], true) && preg_match($r['regex'], $clean));
        $this->assertSame([], $hits);
    }

    public function test_php_without_code_counts_as_harmless(): void
    {
        $this->assertTrue(Scanner::hasNoCode(''));
        $this->assertTrue(Scanner::hasNoCode("\n"));
        $this->assertTrue(Scanner::hasNoCode('<?php'));
        $this->assertTrue(Scanner::hasNoCode("<?php\n// Silence is golden.\n"));
        $this->assertTrue(Scanner::hasNoCode("<?php\n/**\n * Astra\n * @package Astra\n */\n\n// Silence is golden.\n?>\n"));

        $this->assertFalse(Scanner::hasNoCode('<?php @eval(base64_decode($_POST["x"]));'));
        $this->assertFalse(Scanner::hasNoCode("<?php // Silence is golden.\nsystem(\$_GET['c']);"));
        $this->assertFalse(Scanner::hasNoCode('<?php echo 1;'));
        $this->assertFalse(Scanner::hasNoCode('<html><body>phishing page</body></html>'));
        $this->assertFalse(Scanner::hasNoCode('<?= $x ?>'));
    }

    public function test_vulnerability_severity_follows_what_an_attacker_gets_and_who(): void
    {
        $this->assertSame('critical', VulnerabilitySeverity::fromTitle('WordPress Core 4.1.0 - 7.1.4 - Unauthenticated SQL Injection via Nested WP_Meta_Query Relation'));
        $this->assertSame('critical', VulnerabilitySeverity::fromTitle('WordPress Core 4.7.0 - 7.1.3 - Unauthenticated Upgrade-Window Staged-Installer Remote Code Execution'));
        $this->assertSame('high', VulnerabilitySeverity::fromTitle('UpdraftPlus <= 2.26.15.0 - Authenticated (Subscriber+) Second-Order SQL Injection to Remote Code Execution'));
        $this->assertSame('high', VulnerabilitySeverity::fromTitle('Elementor <= 4.3.5 - Unauthenticated Stored Cross-Site Scripting'));
        $this->assertSame('medium', VulnerabilitySeverity::fromTitle('Elementor <= 4.3.4 - Authenticated (Contributor+) Stored Cross-Site Scripting'));
        $this->assertSame('medium', VulnerabilitySeverity::fromTitle('Duplicator < 5.1.0 - Reflected Cross-Site Scripting'));
        $this->assertSame('medium', VulnerabilitySeverity::fromTitle('WordPress Core 4.3.0 - 7.1.4 - Authenticated (Administrator+) Privilege Escalation to Super Administrator'));
        $this->assertSame('low', VulnerabilitySeverity::fromTitle('Secure Custom Fields <= 6.9.7 - Authenticated (Contributor+) Information Exposure'));
        $this->assertSame('high', VulnerabilitySeverity::fromTitle('Core 5.9.0 - 7.1.4 - Cross-Site Request Forgery to Administrator Account Creation'));

        // A real score wins over the title.
        $this->assertSame('critical', VulnerabilitySeverity::of(['score' => 9.8, 'title' => 'Reflected Cross-Site Scripting']));
        $this->assertSame('low', VulnerabilitySeverity::of(['score' => 3.1, 'title' => 'Unauthenticated SQL Injection']));
    }

    public function test_the_update_target_is_the_first_fix_on_the_installed_line(): void
    {
        $patched = ['4.7.39', '6.8.12', '6.9.11', '7.0.8', '7.1.4'];

        $this->assertSame('7.1.4', Scanner::firstFixAfter('7.1.3', $patched));
        $this->assertSame('6.9.11', Scanner::firstFixAfter('6.9.2', $patched));
        $this->assertNull(Scanner::firstFixAfter('7.1.4', $patched));
        $this->assertSame('2.26.16.0', Scanner::firstFixAfter('2.26.14.0', ['2.26.16.0']));
    }

    public function test_comments_are_blanked_without_moving_lines(): void
    {
        $code = "<?php\n/**\n * Example: include 'https://example.com/x.php';\n */\n\$a = 1;\n// eval(base64_decode(\$_POST['x']));\necho \$a;\n";
        $clean = Scanner::withoutComments($code);

        $this->assertStringNotContainsString('https://', $clean);
        $this->assertStringNotContainsString('eval', $clean);
        $this->assertSame(substr_count($code, "\n"), substr_count($clean, "\n"));
        $this->assertStringContainsString('$a = 1;', $clean);
    }

    public function test_double_extensions_are_about_disguised_files_only(): void
    {
        $this->assertNull(Signatures::suspiciousName('wp-content/plugins/duplicator/classes/utilities/class.u.zip.php'));
        $this->assertNotNull(Signatures::suspiciousName('wp-content/uploads/2026/invoice.pdf.php'));
        $this->assertNotNull(Signatures::suspiciousName('wp-content/uploads/2026/logo.png.php'));
    }

    public function test_rclone_progress_lines_are_recognised(): void
    {
        $this->assertSame('320.000 MiB / 1.234 GiB, 26%, 5.000 MiB/s, ETA 3m0s', Shell::progressIn('2026/12/11 11:50:00 ERROR :   320.000 MiB / 1.234 GiB, 26%, 5.000 MiB/s, ETA 3m0s'));
        $this->assertNull(Shell::progressIn('2026/12/11 11:50:00 ERROR : wp-config.php: permission denied'));
    }
}
