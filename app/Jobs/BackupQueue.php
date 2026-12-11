<?php

namespace App\Jobs;

use App\Models\BackupSite;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Where backup work runs, and the lock that keeps one site to one job. */
final class BackupQueue
{
    public static function connection(): string
    {
        // Tests and a stack without a worker run everything inline.
        return config('queue.default') === 'sync' ? 'sync' : 'backups';
    }

    public static function lock(BackupSite|int $site): WithoutOverlapping
    {
        $id = $site instanceof BackupSite ? $site->getKey() : $site;

        return (new WithoutOverlapping('backup-site-'.$id))
            ->releaseAfter(120)
            ->expireAfter(8 * 3600);
    }
}
