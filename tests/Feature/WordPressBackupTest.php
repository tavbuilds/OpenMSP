<?php

namespace Tests\Feature;

use App\Backups\BackupException;
use App\Backups\BackupRunner;
use App\Backups\DownloadBuilder;
use App\Backups\KeyPair;
use App\Backups\Scan\WordfenceFeed;
use App\Backups\Scratch;
use App\Backups\SftpTarget;
use App\Backups\Shell;
use App\Backups\SiteConnection;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\FindingSeverity;
use App\Enums\SftpAuth;
use App\Enums\SiteProtocol;
use App\Filament\Resources\BackupSites\Pages\CreateBackupSite;
use App\Filament\Resources\BackupSites\Pages\EditBackupSite;
use App\Jobs\RunBackup;
use App\Models\BackupSite;
use App\Models\User;
use App\Notifications\BackupAlert;
use App\Support\PlatformSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class WordPressBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    /** @var array<string, string> more files for the fake mirror */
    private array $extraFiles = [];

    /** @var array<string, string> more WordPress.org core checksums */
    private array $extraChecksums = [];

    /** Exit code of the fake `restic backup`; 3 = saved, some files unreadable. */
    private int $resticBackupExit = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Mirrors, caches and downloads go to a throwaway folder.
        $this->storage = sys_get_temp_dir().'/omsp-backup-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);

        PlatformSettings::markOnboardingComplete();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function configureBox(): void
    {
        PlatformSettings::set(PlatformSettings::BACKUP_BOX_HOST, 'u1.your-storagebox.de');
        PlatformSettings::set(PlatformSettings::BACKUP_BOX_USERNAME, 'u1-sub1');
        PlatformSettings::set(PlatformSettings::BACKUP_BOX_PASSWORD, 'box-secret');
        PlatformSettings::set(PlatformSettings::BACKUP_BOX_HOST_KEY, '[u1.your-storagebox.de]:23 ssh-ed25519 AAAAbox');
    }

    private function site(array $attributes = []): BackupSite
    {
        return BackupSite::create([
            'name' => 'Shop',
            'url' => 'https://shop.example',
            'sftp_host' => 'ftp.shop.example',
            'sftp_username' => 'shop',
            'sftp_password' => 'site-secret',
            'sftp_host_key' => 'ftp.shop.example ssh-ed25519 AAAAsite',
            'wp_path' => 'public_html',
            ...$attributes,
        ]);
    }

    /** @return array<string, string> files the fake rclone sync puts in the mirror */
    private function wordpress(): array
    {
        return [
            'wp-settings.php' => "<?php\n// settings\n",
            'wp-config.php' => "<?php\ndefine('DB_NAME', 'shop');\n\$table_prefix = 'wp_';\n",
            'wp-includes/version.php' => "<?php\n\$wp_version = '6.9';\n\$wp_local_package = 'nl_NL';\n",
            'wp-admin/evil.php' => "<?php\n// not part of WordPress\n",
            'wp-content/plugins/hello/hello.php' => "<?php\n/*\nPlugin Name: Hello\nVersion: 1.0\n*/\n",
            'wp-content/uploads/2026/shell.php' => '<?php @eval(base64_decode($_POST["x"]));',
            'wp-content/uploads/2026/photo.jpg' => 'jpeg',
            'wp-content/uploads/astra/index.php' => '',
            'wp-content/uploads/template-kits/index.php' => "<?php\n// Silence is golden.\n",
        ];
    }

    private function fakeTools(array &$seen): void
    {
        $files = $this->wordpress() + $this->extraFiles;

        Process::fake(function (PendingProcess $process) use ($files, &$seen) {
            $command = is_array($process->command) ? $process->command : [$process->command];
            $line = implode(' ', $command);
            $seen[] = $line;

            if (str_contains($line, 'rclone obscure')) {
                return Process::result('obscured');
            }
            if (($command[0] ?? '') === 'rclone' && ($command[1] ?? '') === 'sync') {
                foreach ($files as $path => $contents) {
                    File::ensureDirectoryExists(dirname($command[3].'/'.$path));
                    file_put_contents($command[3].'/'.$path, $contents);
                }

                return Process::result('');
            }
            if (($command[0] ?? '') === 'restic') {
                return match ($command[1] ?? '') {
                    'cat' => Process::result('', 'Fatal: repository does not exist', 10),
                    'backup' => Process::result(
                        is_file($process->path.'/database.sql.gz')
                            ? json_encode(['message_type' => 'summary', 'snapshot_id' => 'abcdef0123456789', 'data_added' => 1234, 'total_files_processed' => 7, 'total_bytes_processed' => 999])
                            : '',
                        $this->resticBackupExit === 3
                            ? json_encode(['message_type' => 'error', 'error' => ['message' => 'permission denied'], 'during' => 'archival', 'item' => 'public_html/locked.php'])
                            : '',
                        $this->resticBackupExit,
                    ),
                    'snapshots' => Process::result('[{"id":"abcdef0123456789"}]'),
                    default => Process::result(''),
                };
            }

            return Process::result('');
        });

        $dump = gzencode("-- OpenMSP database dump\nCREATE TABLE x (id int);\n-- OpenMSP dump completed\n");

        Http::fake([
            'shop.example/*' => function (Request $request) use ($dump) {
                return match ($request->data()['action'] ?? null) {
                    'dump' => Http::response($dump, 200, ['X-OpenMSP-Encoding' => 'gzip']),
                    'hash' => Http::response(
                        json_encode(['wp-settings.php', 20, 1, md5('changed on the server')])."\n".json_encode(['#done', 1])."\n",
                    ),
                    default => Http::response(['ok' => true]),
                };
            },
            'api.wordpress.org/*' => Http::response(['checksums' => [
                'wp-settings.php' => md5("<?php\n// settings\n"),
                'wp-includes/version.php' => md5("<?php\n\$wp_version = '6.9';\n\$wp_local_package = 'nl_NL';\n"),
                ...$this->extraChecksums,
            ]]),
            'downloads.wordpress.org/*' => Http::response('', 404),
        ]);
    }

    public function test_a_backup_mirrors_dumps_snapshots_and_scans(): void
    {
        Notification::fake();
        $this->configureBox();
        $admin = User::factory()->admin()->create();
        $site = $this->site();
        $seen = [];
        $this->fakeTools($seen);

        $run = app(BackupRunner::class)->start($site, BackupTrigger::Manual);

        $this->assertSame(BackupStatus::Success, $run->status, (string) $run->log);
        $this->assertSame('abcdef0123456789', $run->snapshot_id);
        $this->assertSame('6.9', $run->inventory['core']['version']);
        $this->assertSame('1.0', $run->inventory['plugins']['hello']['version']);
        $this->assertNotNull($site->fresh()->repository_initialised_at);
        $this->assertSame(BackupStatus::Success, $site->fresh()->last_status);

        // The files went over SFTP into the mirror and the snapshot holds
        // the mirror and the dump; the dump does not stay behind.
        $work = BackupRunner::workDir($site);
        $this->assertFileExists($work.'/public_html/wp-settings.php');
        $this->assertFileDoesNotExist($work.'/database.sql.gz');
        $this->assertFileExists($work.'/manifest.json');
        $this->assertContains('restic backup --json --host shop --exclude-caches --tag openmsp --tag manual public_html database.sql.gz RESTORE.txt openmsp-manifest.json', $seen);

        // Same size and date on the server, different content: fetched again.
        $this->assertNotEmpty(array_filter($seen, fn ($l) => str_contains($l, '--ignore-times')));

        // The temporary script was uploaded and deleted again.
        $this->assertNotEmpty(array_filter($seen, fn ($l) => str_contains($l, 'rclone rcat site:public_html/openmsp-')));
        $this->assertNotEmpty(array_filter($seen, fn ($l) => str_contains($l, 'rclone deletefile site:public_html/openmsp-')));

        // Retention keeps at least six months and always the newest.
        $this->assertNotEmpty(array_filter($seen, fn ($l) => str_contains($l, 'restic forget --keep-within 183d --keep-last 1 --prune')));

        // No password on any command line.
        foreach ($seen as $line) {
            $this->assertStringNotContainsString('site-secret', $line);
            $this->assertStringNotContainsString('box-secret', $line);
        }
        $this->assertStringNotContainsString('site-secret', (string) $run->log);

        $types = $run->findings->pluck('type')->all();
        $this->assertContains('php_in_uploads', $types);
        $this->assertSame(
            ['wp-content/uploads/2026/shell.php'],
            $run->findings->where('type', 'php_in_uploads')->pluck('path')->values()->all(),
            'empty and comment-only index.php files are not reported',
        );
        $this->assertContains('malware_pattern', $types);
        $this->assertContains('core_unknown', $types);
        $this->assertNotContains('core_modified', $types, 'wp-settings.php matches WordPress.org after the re-download');

        Notification::assertSentTo($admin, BackupAlert::class);
    }

    public function test_a_snapshot_with_unreadable_files_still_counts_with_a_warning(): void
    {
        Notification::fake();
        $this->configureBox();
        $site = $this->site();
        $seen = [];
        $this->resticBackupExit = 3;
        $this->fakeTools($seen);

        $run = app(BackupRunner::class)->start($site, BackupTrigger::Manual);

        $this->assertSame(BackupStatus::Warning, $run->status, (string) $run->log);
        $this->assertSame('abcdef0123456789', $run->snapshot_id);
        $this->assertStringContainsString('public_html/locked.php', (string) $run->error);
        $this->assertTrue($run->isRestorable());
    }

    public function test_an_acknowledged_finding_stays_quiet_next_time(): void
    {
        Notification::fake();
        $this->configureBox();
        User::factory()->admin()->create();
        $site = $this->site();
        $seen = [];
        $this->fakeTools($seen);

        $first = app(BackupRunner::class)->start($site, BackupTrigger::Manual);
        $first->findings()->update(['acknowledged_at' => now()]);

        $second = app(BackupRunner::class)->start($site, BackupTrigger::Scheduled);

        $this->assertGreaterThan(0, $second->findings()->count());
        $this->assertSame(0, $second->findings()->whereNull('acknowledged_at')->count());
        $this->assertSame(0, $site->openFindingsCount());
    }

    public function test_a_failed_dump_fails_the_run_mails_staff_and_removes_the_script(): void
    {
        Notification::fake();
        $this->configureBox();
        $admin = User::factory()->admin()->create();
        $site = $this->site();
        $seen = [];

        Process::fake(function (PendingProcess $process) use (&$seen) {
            $seen[] = implode(' ', (array) $process->command);

            return Process::result(str_contains(implode(' ', (array) $process->command), 'obscure') ? 'x' : '');
        });
        Http::fake(['shop.example/*' => function (Request $request) {
            return ($request->data()['action'] ?? null) === 'dump'
                ? Http::response(['ok' => false, 'error' => 'Database connection failed: Access denied for site-secret'], 500)
                : Http::response(['ok' => true]);
        }]);

        $run = app(BackupRunner::class)->start($site, BackupTrigger::Scheduled);

        $this->assertSame(BackupStatus::Failed, $run->status);
        $this->assertStringContainsString('Access denied', (string) $run->error);
        $this->assertStringNotContainsString('site-secret', (string) $run->error);
        $this->assertNotEmpty(array_filter($seen, fn ($l) => str_contains($l, 'rclone deletefile site:public_html/openmsp-')));
        Notification::assertSentTo($admin, BackupAlert::class);
    }

    public function test_due_sites_are_queued_once_a_night(): void
    {
        Bus::fake([RunBackup::class]);
        $site = $this->site(['run_at' => '03:00']);
        $this->site(['name' => 'Paused', 'enabled' => false]);

        $this->travelTo(now()->setTime(2, 59));
        $this->artisan('backups:dispatch')->assertSuccessful();
        Bus::assertNotDispatched(RunBackup::class, 'storage not configured yet');

        $this->configureBox();
        $this->artisan('backups:dispatch');
        Bus::assertNotDispatched(RunBackup::class, 'not 03:00 yet');

        $this->travelTo(now()->setTime(3, 7));
        $this->artisan('backups:dispatch');
        $this->artisan('backups:dispatch');

        Bus::assertDispatchedTimes(RunBackup::class, 1);
        $this->assertSame(1, $site->runs()->count());
        $this->assertSame(BackupTrigger::Scheduled, $site->runs()->first()->trigger);
    }

    public function test_a_new_site_gets_a_slug_a_repository_password_and_default_exclusions(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(CreateBackupSite::class)
            ->fillForm([
                'name' => 'Bakkerij de Vries',
                'url' => 'https://www.bakkerij.example',
                'sftp_host' => 'ftp.bakkerij.example',
                'sftp_port' => 22,
                'sftp_username' => 'bakker',
                'sftp_auth' => 'password',
                'sftp_password' => 'brood123',
                'wp_path' => 'public_html',
                'db_method' => 'agent',
                'retention_days' => 183,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $site = BackupSite::query()->firstOrFail();
        $this->assertSame('bakkerij-de-vries', $site->slug);
        $this->assertSame('brood123', $site->sftp_password);
        $this->assertStringNotContainsString('brood123', (string) $site->getRawOriginal('sftp_password'));
        $this->assertSame(48, strlen((string) $site->repository_password));
        $this->assertContains('wp-content/cache/**', $site->excludePatterns());
        $this->assertSame('backups/bakkerij-de-vries', $site->repositoryPath());
    }

    public function test_retention_below_six_months_is_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(CreateBackupSite::class)
            ->fillForm([
                'name' => 'Kort',
                'url' => 'https://kort.example',
                'sftp_host' => 'ftp.kort.example',
                'sftp_username' => 'kort',
                'sftp_password' => 'x',
                'retention_days' => 30,
            ])
            ->call('create')
            ->assertHasFormErrors(['retention_days']);
    }

    public function test_pages_open_for_staff_and_storage_settings_only_for_admins(): void
    {
        $site = $this->site();

        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/backups')->assertOk()->assertSee('Shop');
        $this->get('/admin/backups/create')->assertOk();
        $this->get('/admin/backups/'.$site->getKey())->assertOk();
        $this->get('/admin/backup-storage')->assertOk()->assertSee('Storage Box');

        $this->actingAs(User::factory()->sales()->create());
        $this->get('/admin/backups')->assertOk();
        $this->get('/admin/backup-storage')->assertForbidden();
    }

    public function test_quarantine_folder_sits_next_to_the_web_root(): void
    {
        $this->assertSame('openmsp-quarantine', $this->site(['wp_path' => 'public_html'])->remoteQuarantinePath());
        $this->assertSame('domains/x.nl/openmsp-quarantine', $this->site(['name' => 'b', 'wp_path' => 'domains/x.nl/public_html'])->remoteQuarantinePath());
        $this->assertSame('/var/www/openmsp-quarantine', $this->site(['name' => 'c', 'wp_path' => '/var/www/html'])->remoteQuarantinePath());
        $this->assertSame('openmsp-quarantine', $this->site(['name' => 'd', 'wp_path' => ''])->remoteQuarantinePath());
    }

    public function test_downloads_need_a_signature_and_an_admin(): void
    {
        File::ensureDirectoryExists(DownloadBuilder::directory());
        $name = 'shop_2026-12-10_0300_abcdefghijklmnop.zip';
        file_put_contents(DownloadBuilder::directory().'/'.$name, 'zip');
        $signed = URL::temporarySignedRoute('backups.download', now()->addHour(), ['file' => $name]);

        $this->actingAs(User::factory()->admin()->create());
        $this->get('/backups/download/'.$name)->assertForbidden();
        $this->get($signed)->assertOk()->assertDownload($name);

        $this->actingAs(User::factory()->sales()->create());
        $this->get($signed)->assertForbidden();
    }

    public function test_a_generated_key_pair_belongs_together(): void
    {
        if (! (new ExecutableFinder)->find('ssh-keygen')) {
            $this->markTestSkipped('ssh-keygen is not installed.');
        }

        $pair = KeyPair::generate('openmsp-shop');
        $this->assertStringStartsWith('ssh-ed25519 ', $pair->publicKey);
        $this->assertStringEndsWith(' openmsp-shop', $pair->publicKey);
        $this->assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', $pair->privateKey);
        $this->assertSame(
            implode(' ', array_slice(explode(' ', $pair->publicKey), 0, 2)),
            implode(' ', array_slice(explode(' ', (string) KeyPair::publicFrom($pair->privateKey)), 0, 2)),
        );

        $this->assertStringStartsWith('ssh-rsa ', KeyPair::generate('openmsp-shop', 'rsa')->publicKey);
    }

    public function test_the_form_generates_a_key_and_saves_both_halves(): void
    {
        if (! (new ExecutableFinder)->find('ssh-keygen')) {
            $this->markTestSkipped('ssh-keygen is not installed.');
        }

        $this->actingAs(User::factory()->admin()->create());

        $page = Livewire::test(CreateBackupSite::class)
            ->fillForm([
                'name' => 'Directadmin klant',
                'url' => 'https://klant.example',
                'sftp_host' => 'server.example',
                'sftp_port' => 22,
                'sftp_username' => 'klant',
                'sftp_auth' => 'key',
                'db_method' => 'ssh',
                'retention_days' => 183,
            ])
            ->callAction(TestAction::make('generateKey')->schemaComponent('sftpKeyActions', schema: 'form'), ['type' => 'ed25519']);

        $public = $page->get('data.sftp_public_key');
        $this->assertStringStartsWith('ssh-ed25519 ', (string) $public);
        $this->assertStringEndsWith('openmsp-directadmin-klant', (string) $public);

        $page->call('create')->assertHasNoFormErrors();

        $site = BackupSite::query()->firstOrFail();
        $this->assertSame($public, $site->sftp_public_key);
        $this->assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', (string) $site->sftp_private_key);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $site->getRawOriginal('sftp_private_key'));
        $this->assertStringStartsWith(
            implode(' ', array_slice(explode(' ', (string) $public), 0, 2)),
            (string) KeyPair::publicFrom((string) $site->sftp_private_key),
        );

        $this->get('/admin/backups/'.$site->getKey())->assertOk()->assertSee(substr((string) $public, 0, 40));
    }

    public function test_a_refused_ssh_login_says_so(): void
    {
        $site = $this->site(['db_method' => 'ssh', 'sftp_auth' => 'key', 'sftp_private_key' => 'key', 'sftp_password' => null]);

        Process::fake(fn () => Process::result('', 'klant@server: Permission denied (publickey).', 255));

        $connection = new SiteConnection($site, new Shell);
        try {
            BackupRunner::channelFor($connection)->ping();
            $this->fail('No exception');
        } catch (BackupException $e) {
            $this->assertStringContainsString('SSH login failed', $e->getMessage());
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        } finally {
            $connection->close();
        }
    }

    public function test_a_host_or_login_cannot_smuggle_ssh_options(): void
    {
        foreach (['-oProxyCommand=touch /tmp/pwned', 'host name', 'a;b'] as $host) {
            try {
                new SftpTarget($host, 22, 'shop');
                $this->fail('Accepted host '.$host);
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            new SftpTarget('ftp.example', 22, '-oProxyCommand=x');
            $this->fail('Accepted a username that starts with a dash');
        } catch (BackupException) {
            $this->addToAssertionCount(1);
        }

        $scratch = Scratch::make();
        try {
            [$command] = (new SftpTarget('ftp.example', 2222, 'shop', privateKey: 'key', hostKey: 'ftp.example ssh-ed25519 AAAA'))->sshCommand($scratch);
        } finally {
            $scratch->remove();
        }
        $this->assertSame(['-l', 'shop', '--', 'ftp.example'], array_slice($command, -4));

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(CreateBackupSite::class)
            ->fillForm([
                'name' => 'Evil',
                'url' => 'https://evil.example',
                'sftp_host' => '-oProxyCommand=touch /tmp/pwned',
                'sftp_username' => '-x',
                'sftp_password' => 'x',
                'retention_days' => 183,
            ])
            ->call('create')
            ->assertHasFormErrors(['sftp_host', 'sftp_username']);
    }

    public function test_a_stored_password_does_not_follow_a_changed_host(): void
    {
        $this->actingAs(User::factory()->sales()->create());
        $site = $this->site(['db_password' => 'db-secret']);

        // Same target, password left empty: kept.
        Livewire::test(EditBackupSite::class, ['record' => $site->getKey()])
            ->fillForm(['notes' => 'checked'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('site-secret', $site->fresh()->sftp_password);
        $this->assertSame('db-secret', $site->fresh()->db_password);

        // Another host without the password again: refused.
        Livewire::test(EditBackupSite::class, ['record' => $site->getKey()])
            ->fillForm(['sftp_host' => 'attacker.example'])
            ->call('save')
            ->assertHasErrors(['data.sftp_password']);
        $this->assertSame('ftp.shop.example', $site->fresh()->sftp_host);

        // Another site address: the stored database password is dropped.
        Livewire::test(EditBackupSite::class, ['record' => $site->getKey()])
            ->fillForm(['url' => 'https://attacker.example'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($site->fresh()->db_password);
        $this->assertSame('site-secret', $site->fresh()->sftp_password);

        $this->assertTrue($site->fresh()->passwordStillFor(['sftp_host' => 'ftp.shop.example', 'sftp_port' => 22, 'sftp_username' => 'shop']));
        $this->assertFalse($site->fresh()->passwordStillFor(['sftp_host' => 'ftp.shop.example', 'sftp_port' => 2222, 'sftp_username' => 'shop']));
    }

    public function test_switching_to_a_key_and_back_does_not_carry_the_password_to_a_new_host(): void
    {
        $this->actingAs(User::factory()->sales()->create());
        $site = $this->site();

        // Key login with another host: the stored password is dropped.
        Livewire::test(EditBackupSite::class, ['record' => $site->getKey()])
            ->fillForm(['sftp_auth' => 'key', 'sftp_private_key' => 'a-key', 'sftp_host' => 'attacker.example'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($site->fresh()->sftp_password);

        // Back to password login without typing one: refused, nothing to reuse.
        Livewire::test(EditBackupSite::class, ['record' => $site->getKey()])
            ->fillForm(['sftp_auth' => 'password'])
            ->call('save')
            ->assertHasErrors(['data.sftp_password']);
        $this->assertNull($site->fresh()->sftp_password);
        $this->assertSame(SftpAuth::Key, $site->fresh()->sftp_auth);
    }

    public function test_ftp_logins_use_rclones_ftp_backend(): void
    {
        $shell = new class extends Shell
        {
            public function run(array|string $command, array $env = [], ?string $cwd = null, ?string $input = null, int $timeout = 3600, ?callable $output = null): ProcessResult
            {
                return new FakeProcessResult(output: 'obscured');
            }
        };
        $scratch = Scratch::make();

        try {
            $ftps = (new SftpTarget('ftp.example', 21, 'shop', 'pw', protocol: SiteProtocol::Ftps))->rcloneEnv('site', $scratch, $shell);
            $this->assertSame('ftp', $ftps['RCLONE_CONFIG_SITE_TYPE']);
            $this->assertSame('true', $ftps['RCLONE_CONFIG_SITE_EXPLICIT_TLS']);
            $this->assertSame('obscured', $ftps['RCLONE_CONFIG_SITE_PASS']);
            $this->assertArrayNotHasKey('RCLONE_CONFIG_SITE_NO_CHECK_CERTIFICATE', $ftps);

            $implicit = (new SftpTarget('ftp.example', 990, 'shop', 'pw', protocol: SiteProtocol::Ftps, verifyTls: false))->rcloneEnv('site', $scratch, $shell);
            $this->assertSame('true', $implicit['RCLONE_CONFIG_SITE_TLS']);
            $this->assertSame('true', $implicit['RCLONE_CONFIG_SITE_NO_CHECK_CERTIFICATE']);

            $plain = (new SftpTarget('ftp.example', 21, 'shop', 'pw', protocol: SiteProtocol::Ftp))->rcloneEnv('site', $scratch, $shell);
            $this->assertArrayNotHasKey('RCLONE_CONFIG_SITE_EXPLICIT_TLS', $plain);
            $this->assertArrayNotHasKey('RCLONE_CONFIG_SITE_TLS', $plain);

            $this->expectException(BackupException::class);
            (new SftpTarget('ftp.example', 21, 'shop', 'pw', protocol: SiteProtocol::Ftp))->sshCommand($scratch);
        } finally {
            $scratch->remove();
        }
    }

    public function test_ftp_sites_cannot_use_the_ssh_method(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(CreateBackupSite::class)
            ->fillForm([
                'name' => 'Alleen ftp',
                'url' => 'https://ftp-only.example',
                'protocol' => 'ftps',
                'sftp_host' => 'ftp.ftp-only.example',
                'sftp_port' => 21,
                'sftp_username' => 'klant',
                'sftp_password' => 'geheim',
                'db_method' => 'ssh',
                'retention_days' => 183,
            ])
            ->call('create')
            ->assertHasFormErrors(['db_method']);

        Livewire::test(CreateBackupSite::class)
            ->fillForm([
                'name' => 'Alleen ftp',
                'url' => 'https://ftp-only.example',
                'protocol' => 'ftps',
                'sftp_host' => 'ftp.ftp-only.example',
                'sftp_port' => 21,
                'sftp_username' => 'klant',
                'sftp_password' => 'geheim',
                'db_method' => 'agent',
                'retention_days' => 183,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $site = BackupSite::query()->where('name', 'Alleen ftp')->firstOrFail();
        $this->assertSame(SiteProtocol::Ftps, $site->protocol);
        $this->assertContains('wp-content/uploads/mainwp/backup*/**', $site->excludePatterns());
    }

    public function test_a_site_added_after_three_gets_one_first_backup_not_two(): void
    {
        $this->travelTo(now()->setTime(11, 0));
        $site = $this->site(['run_at' => '03:00']);

        $this->assertTrue($site->isDue(), 'a new site gets its first backup straight away');

        $site->runs()->create(['trigger' => BackupTrigger::Manual, 'status' => BackupStatus::Success]);
        $this->assertFalse($site->fresh()->isDue(), 'a manual backup today counts');

        $failed = $this->site(['name' => 'Other', 'run_at' => '03:00']);
        $failed->runs()->create(['trigger' => BackupTrigger::Manual, 'status' => BackupStatus::Failed]);
        $this->assertTrue($failed->fresh()->isDue(), 'a failed manual backup does not');

        $this->travelTo(now()->addDay()->setTime(3, 1));
        $this->assertTrue($site->fresh()->isDue(), 'the next night runs as usual');
    }

    public function test_vulnerabilities_are_grouped_per_component_and_nested_installs_are_checked(): void
    {
        Notification::fake();
        $this->configureBox();
        PlatformSettings::set(PlatformSettings::BACKUP_WORDFENCE_API_KEY, 'wf-key');
        $feed = app(WordfenceFeed::class);
        File::ensureDirectoryExists(dirname($feed->indexFile()));
        file_put_contents($feed->indexFile(), json_encode([
            'core:wordpress' => [
                ['id' => 'a', 'title' => 'WordPress Core 4.1.0 - 6.9.1 - Unauthenticated SQL Injection', 'cve' => 'CVE-1', 'score' => null, 'rating' => null, 'ranges' => [['4.1.0', true, '6.9.1', true]], 'patched' => ['6.8.5', '6.9.2']],
                ['id' => 'b', 'title' => 'WordPress Core 5.0 - 6.9.1 - Authenticated (Contributor+) Stored Cross-Site Scripting', 'cve' => null, 'score' => null, 'rating' => null, 'ranges' => [['5.0', true, '6.9.1', true]], 'patched' => ['6.9.2']],
                ['id' => 'c', 'title' => 'WordPress Core - All Known Versions - Cleartext Storage of wp_signups.activation_key', 'cve' => null, 'score' => null, 'rating' => null, 'ranges' => [['*', true, '*', true]], 'patched' => []],
            ],
        ]));

        $site = $this->site();
        $seen = [];
        $this->extraFiles = [
            'events-old/wp-settings.php' => "<?php\n// settings\n",
            'events-old/wp-includes/version.php' => "<?php\n\$wp_version = '6.9';\n\$wp_local_package = 'nl_NL';\n",
            'events-old/wp-includes/Text/Diff/Engine/shell.php' => "<?php\n// diff engine\n",
            'wp-content/uploads/astra/index.php' => '',
        ];
        $this->extraChecksums = ['wp-includes/Text/Diff/Engine/shell.php' => md5("<?php\n// diff engine\n")];
        $this->fakeTools($seen);

        $run = app(BackupRunner::class)->start($site, BackupTrigger::Manual);
        $vulnerable = $run->findings->where('type', 'vulnerable');

        // One finding per WordPress install, plus one info for the issue
        // that every version has.
        $main = $vulnerable->first(fn ($f) => $f->path === null && $f->severity !== FindingSeverity::Info);
        $this->assertNotNull($main);
        $this->assertSame(FindingSeverity::Critical, $main->severity);
        $this->assertCount(2, $main->details['vulnerabilities']);
        $this->assertSame('6.9.2', $main->details['update_to']);
        $this->assertStringContainsString('6.9.2', $main->message);
        $this->assertNotNull($vulnerable->first(fn ($f) => $f->path === null && $f->severity === FindingSeverity::Info));

        $nested = $vulnerable->first(fn ($f) => $f->path === 'events-old/' && $f->severity !== FindingSeverity::Info);
        $this->assertNotNull($nested, 'the WordPress in events-old is checked too');
        $this->assertContains('events-old/', $run->scan_summary['nested']);

        // The real WordPress file named shell.php is verified, not flagged.
        $this->assertFalse($run->findings->contains(fn ($f) => $f->path === 'events-old/wp-includes/Text/Diff/Engine/shell.php'));
        $this->assertFalse($run->findings->contains(fn ($f) => $f->path === 'wp-content/uploads/astra/index.php'));

        // The info finding does not count as open or as an update.
        $this->assertSame(2, $site->updatesNeededCount());
    }

    public function test_ok_for_all_sites_keeps_the_finding_quiet_on_other_sites(): void
    {
        Notification::fake();
        $this->configureBox();
        User::factory()->admin()->create();
        $seen = [];
        $this->fakeTools($seen);

        $first = $this->site();
        $run = app(BackupRunner::class)->start($first, BackupTrigger::Manual);
        $finding = $run->findings()->where('type', 'php_in_uploads')->firstOrFail();
        $finding->forceFill(['acknowledged_at' => now(), 'acknowledged_globally' => true])->save();

        $second = $this->site(['name' => 'Second']);
        $other = app(BackupRunner::class)->start($second, BackupTrigger::Manual);

        $twin = $other->findings()->where('fingerprint', $finding->fingerprint)->firstOrFail();
        $this->assertNotNull($twin->acknowledged_at);
        $this->assertTrue($twin->acknowledged_globally);
    }
}
