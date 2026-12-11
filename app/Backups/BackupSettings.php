<?php

namespace App\Backups;

use App\Support\PlatformSettings;
use Illuminate\Support\Str;

/**
 * Typed access to the backup settings stored in PlatformSettings.
 */
final class BackupSettings
{
    public const DEFAULT_PORT = 23;

    public const DEFAULT_PREFIX = 'backups';

    public const DEFAULT_RUN_AT = '03:00';

    public static function boxHost(): ?string
    {
        $host = trim((string) PlatformSettings::get(PlatformSettings::BACKUP_BOX_HOST));

        return $host === '' ? null : $host;
    }

    public static function boxPort(): int
    {
        $port = (int) PlatformSettings::get(PlatformSettings::BACKUP_BOX_PORT, self::DEFAULT_PORT);

        return $port > 0 && $port < 65536 ? $port : self::DEFAULT_PORT;
    }

    public static function boxUsername(): ?string
    {
        $user = trim((string) PlatformSettings::get(PlatformSettings::BACKUP_BOX_USERNAME));

        return $user === '' ? null : $user;
    }

    public static function boxPassword(): ?string
    {
        $value = PlatformSettings::get(PlatformSettings::BACKUP_BOX_PASSWORD);

        return filled($value) ? (string) $value : null;
    }

    public static function boxPrivateKey(): ?string
    {
        $value = PlatformSettings::get(PlatformSettings::BACKUP_BOX_PRIVATE_KEY);

        return filled($value) ? (string) $value : null;
    }

    public static function boxPublicKey(): ?string
    {
        $value = PlatformSettings::get(PlatformSettings::BACKUP_BOX_PUBLIC_KEY);

        return filled($value) ? (string) $value : null;
    }

    public static function boxHostKey(): ?string
    {
        $value = PlatformSettings::get(PlatformSettings::BACKUP_BOX_HOST_KEY);

        return filled($value) ? (string) $value : null;
    }

    public static function pathPrefix(): string
    {
        $prefix = trim((string) PlatformSettings::get(PlatformSettings::BACKUP_PATH_PREFIX, self::DEFAULT_PREFIX), '/ ');

        return $prefix === '' ? self::DEFAULT_PREFIX : $prefix;
    }

    public static function defaultRunAt(): string
    {
        $value = (string) PlatformSettings::get(PlatformSettings::BACKUP_DEFAULT_RUN_AT, self::DEFAULT_RUN_AT);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : self::DEFAULT_RUN_AT;
    }

    public static function wordfenceApiKey(): ?string
    {
        $value = PlatformSettings::get(PlatformSettings::BACKUP_WORDFENCE_API_KEY);

        return filled($value) ? (string) $value : null;
    }

    public static function configured(): bool
    {
        return self::boxHost() !== null
            && self::boxUsername() !== null
            && (self::boxPassword() !== null || self::boxPrivateKey() !== null);
    }

    /**
     * The recovery password is created once and added as a second key to
     * every repository, so one password opens all of them without OpenMSP.
     */
    public static function recoveryPassword(): string
    {
        $value = PlatformSettings::get(PlatformSettings::BACKUP_RECOVERY_PASSWORD);
        if (filled($value)) {
            return (string) $value;
        }

        $value = Str::password(40, symbols: false);
        PlatformSettings::set(PlatformSettings::BACKUP_RECOVERY_PASSWORD, $value);

        return $value;
    }

    public static function recoveryPasswordShown(): bool
    {
        return filled(PlatformSettings::get(PlatformSettings::BACKUP_RECOVERY_SHOWN_AT));
    }

    /** Local working area: mirrors, caches, downloads. */
    public static function workPath(string $path = ''): string
    {
        $base = storage_path('app/backups');

        return $path === '' ? $base : $base.'/'.ltrim($path, '/');
    }
}
