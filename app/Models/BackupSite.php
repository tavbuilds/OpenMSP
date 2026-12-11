<?php

namespace App\Models;

use App\Backups\BackupSettings;
use App\Enums\BackupDatabaseMethod;
use App\Enums\BackupStatus;
use App\Enums\SftpAuth;
use App\Enums\SiteProtocol;
use App\Models\Concerns\Auditable;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * A WordPress site that OpenMSP backs up over SFTP into its own restic
 * repository on the Storage Box.
 */
class BackupSite extends Model
{
    use Auditable;

    /**
     * Caches, other backup plugins' archives and logs. Each is a pattern in
     * rclone's filter syntax, relative to the WordPress folder.
     *
     * @var list<string>
     */
    public const DEFAULT_EXCLUDES = [
        'wp-content/cache/**',
        'wp-content/et-cache/**',
        'wp-content/litespeed/**',
        'wp-content/w3tc-config/**',
        'wp-content/upgrade/**',
        'wp-content/upgrade-temp-backup/**',
        'wp-content/updraft/**',
        'wp-content/ai1wm-backups/**',
        'wp-content/backups-dup-lite/**',
        'wp-content/backups-dup-pro/**',
        'wp-content/uploads/backwpup*/**',
        'wp-content/backup-db/**',
        'wp-content/wpvividbackups/**',
        'wp-content/debug.log',
        'error_log',
        '**/error_log',
        '.well-known/acme-challenge/**',
        'openmsp-*.php',
        'wp-content/uploads/mainwp/backup*/**',
    ];

    protected $fillable = [
        'company_id', 'name', 'slug', 'url', 'enabled', 'run_at',
        'protocol', 'sftp_host', 'sftp_port', 'sftp_username', 'sftp_auth', 'sftp_password', 'ftp_verify_tls',
        'sftp_private_key', 'sftp_public_key', 'sftp_host_key', 'wp_path', 'quarantine_path',
        'db_method', 'db_prefix_only', 'db_host', 'db_name', 'db_username', 'db_password',
        'detected', 'exclude_rules', 'retention_days', 'notes',
    ];

    protected $hidden = [
        'sftp_password', 'sftp_private_key', 'db_password', 'repository_password',
    ];

    protected $attributes = [
        'enabled' => true,
        'protocol' => 'sftp',
        'ftp_verify_tls' => true,
        'sftp_port' => 22,
        'sftp_auth' => 'password',
        'wp_path' => 'public_html',
        'db_method' => 'agent',
        'db_prefix_only' => false,
        'retention_days' => 183,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'sftp_port' => 'integer',
            'protocol' => SiteProtocol::class,
            'ftp_verify_tls' => 'boolean',
            'sftp_auth' => SftpAuth::class,
            'sftp_password' => 'encrypted',
            'sftp_private_key' => 'encrypted',
            'db_method' => BackupDatabaseMethod::class,
            'db_prefix_only' => 'boolean',
            'db_password' => 'encrypted',
            'detected' => 'array',
            'retention_days' => 'integer',
            'repository_password' => 'encrypted',
            'repository_initialised_at' => 'datetime',
            'last_run_at' => 'datetime',
            'last_status' => BackupStatus::class,
        ];
    }

    /** @return list<string> */
    protected function auditRedactedFields(): array
    {
        return ['sftp_password', 'sftp_private_key', 'db_password', 'repository_password'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $site): void {
            if (! filled($site->slug)) {
                $site->slug = self::uniqueSlug($site->name ?: (string) parse_url((string) $site->url, PHP_URL_HOST));
            }
            if (! filled($site->repository_password)) {
                $site->repository_password = Str::password(48, symbols: false);
            }
            if ($site->exclude_rules === null) {
                $site->exclude_rules = implode("\n", self::DEFAULT_EXCLUDES);
            }
        });
    }

    public static function uniqueSlug(string $source): string
    {
        $base = Str::slug(str_replace('.', '-', strtolower(trim($source)))) ?: 'site';
        $slug = $base;
        $i = 2;
        while (self::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /**
     * May the stored SFTP password still be used for this login target?
     * A password goes to whichever server is asked, so it is only reused
     * for the host, port and user it was entered for. A private key never
     * leaves OpenMSP during a login, so it needs no such check.
     *
     * @param  array<string, mixed>  $target  host, port, username
     */
    public function passwordStillFor(array $target): bool
    {
        $protocol = $target['protocol'] ?? $this->protocol;
        $protocol = $protocol instanceof SiteProtocol ? $protocol : SiteProtocol::tryFrom((string) $protocol);

        // Also the protocol: from FTPS to plain FTP the same password would
        // cross the internet readable.
        return $protocol === $this->protocol
            && trim((string) ($target['sftp_host'] ?? '')) === (string) $this->sftp_host
            && (int) ($target['sftp_port'] ?? 22) === (int) $this->sftp_port
            && trim((string) ($target['sftp_username'] ?? '')) === (string) $this->sftp_username;
    }

    /**
     * The database password reaches the site address (temporary script)
     * and the SFTP host (SSH method); it stays only while both are the same.
     *
     * @param  array<string, mixed>  $target
     */
    public function databasePasswordStillFor(array $target): bool
    {
        return $this->passwordStillFor($target)
            && rtrim(trim((string) ($target['url'] ?? '')), '/') === $this->siteUrl();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    public function latestRun(): HasOne
    {
        return $this->hasOne(BackupRun::class)->latestOfMany();
    }

    public function findings(): HasMany
    {
        return $this->hasMany(BackupFinding::class);
    }

    public function restores(): HasMany
    {
        return $this->hasMany(BackupRestore::class);
    }

    /** Open findings of the most recent finished run. */
    public function openFindingsCount(): int
    {
        $run = $this->runs()
            ->whereIn('status', [BackupStatus::Success->value, BackupStatus::Warning->value])
            ->latest('id')
            ->first();

        return $run ? $run->findings()->whereNull('acknowledged_at')->where('severity', '!=', 'info')->count() : 0;
    }

    /**
     * Plugins, themes or WordPress versions in the latest backup that have
     * known vulnerabilities with a fix: what needs updating.
     */
    public function updatesNeededCount(): int
    {
        $run = $this->runs()
            ->whereIn('status', [BackupStatus::Success->value, BackupStatus::Warning->value])
            ->latest('id')
            ->first();

        return $run ? $run->findings()
            ->where('type', 'vulnerable')
            ->where('severity', '!=', 'info')
            ->whereNull('acknowledged_at')
            ->count() : 0;
    }

    /** @return list<string> */
    public function excludePatterns(): array
    {
        $lines = preg_split('/\R/', (string) $this->exclude_rules) ?: [];

        return array_values(array_filter(
            array_map('trim', $lines),
            fn (string $line) => $line !== '' && ! str_starts_with($line, '#'),
        ));
    }

    /** WordPress folder on the server, relative to the SFTP login folder. */
    public function remotePath(): string
    {
        $path = trim((string) $this->wp_path);

        return $path === '' || $path === '/' ? '' : rtrim($path, '/');
    }

    /**
     * Where a restore parks the files it replaces or removes. Outside the
     * web root by default so nothing in it can be requested over HTTP.
     */
    public function remoteQuarantinePath(): string
    {
        if (filled($this->quarantine_path)) {
            return rtrim((string) $this->quarantine_path, '/');
        }

        $path = $this->remotePath();
        if ($path === '') {
            // The login folder is the web root; the restore also drops a
            // deny-all .htaccess in there.
            return 'openmsp-quarantine';
        }

        $parent = dirname($path);

        return match ($parent) {
            '.' => 'openmsp-quarantine',
            '/' => '/openmsp-quarantine',
            default => $parent.'/openmsp-quarantine',
        };
    }

    public function repositoryPath(): string
    {
        return trim(BackupSettings::pathPrefix(), '/').'/'.$this->slug;
    }

    public function siteUrl(): string
    {
        return rtrim((string) $this->url, '/');
    }

    public function runTime(): string
    {
        $time = $this->run_at ?: BackupSettings::defaultRunAt();

        return preg_match('/^\d{2}:\d{2}$/', (string) $time) ? (string) $time : '03:00';
    }

    /** The scheduled moment of today (in the app timezone). */
    public function scheduledMomentOn(CarbonInterface $day): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $this->runTime()));

        return CarbonImmutable::parse($day->toDateString(), config('app.timezone'))->setTime($h, $m);
    }

    public function isDue(?CarbonInterface $now = null): bool
    {
        if (! $this->enabled) {
            return false;
        }

        $now = CarbonImmutable::instance($now ?? now())->setTimezone(config('app.timezone'));
        $moment = $this->scheduledMomentOn($now);

        if ($now->lt($moment)) {
            return false;
        }

        // Done for today: the scheduled run has been tried, or any backup
        // since this morning's moment succeeded. A site added in the
        // afternoon still gets its first backup within a minute, but not a
        // second one right after a manual backup.
        return ! $this->runs()
            ->where('created_at', '>=', $moment)
            ->where(fn ($q) => $q
                ->where('trigger', 'scheduled')
                ->orWhereIn('status', [BackupStatus::Success->value, BackupStatus::Warning->value]))
            ->exists();
    }

    public function statusColor(): string
    {
        return $this->last_status?->getColor() ?? 'gray';
    }
}
