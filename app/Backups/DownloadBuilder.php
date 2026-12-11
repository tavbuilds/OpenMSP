<?php

namespace App\Backups;

use App\Models\BackupRun;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Turns a snapshot into a file to download: the whole thing as a zip, or
 * the database dump alone. Files live for 24 hours.
 */
class DownloadBuilder
{
    public const LIFETIME_HOURS = 24;

    public static function directory(): string
    {
        return BackupSettings::workPath('downloads');
    }

    /** @return string the file name inside directory() */
    public function build(BackupRun $run, string $kind): string
    {
        if (! $run->isRestorable()) {
            throw new BackupException(__('This backup is no longer on the Storage Box.'));
        }

        File::ensureDirectoryExists(self::directory());
        $site = $run->site;
        $stamp = ($run->started_at ?? $run->created_at)->format('Y-m-d_Hi');
        $name = $site->slug.'_'.$stamp.'_'.Str::lower(Str::random(16)).($kind === 'database' ? '.sql.gz' : '.zip');

        $restic = new Restic($site, new Shell);
        try {
            if ($kind === 'database') {
                $restic->dumpTo((string) $run->snapshot_id, '/'.BackupRunner::DUMP, self::directory().'/'.$name, zip: false);
            } else {
                $restic->dumpTo((string) $run->snapshot_id, '/', self::directory().'/'.$name, zip: true);
            }
        } finally {
            $restic->close();
        }

        return $name;
    }

    public static function path(string $name): ?string
    {
        if (! preg_match('/^[a-z0-9-]+_\d{4}-\d{2}-\d{2}_\d{4}_[a-z0-9]{16}\.(?:zip|sql\.gz)$/', $name)) {
            return null;
        }

        $path = self::directory().'/'.$name;

        return is_file($path) ? $path : null;
    }

    public static function prune(): int
    {
        $removed = 0;
        foreach (File::glob(self::directory().'/*') as $file) {
            if (filemtime($file) < time() - self::LIFETIME_HOURS * 3600) {
                @unlink($file);
                $removed++;
            }
        }

        return $removed;
    }
}
