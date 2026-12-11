<?php

namespace App\Jobs;

use App\Backups\Restic;
use App\Backups\Shell;
use App\Models\BackupSite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Deletes a removed site's repository from the Storage Box. Carries the
 * slug itself because the site row is gone by the time this runs.
 */
class DestroyBackupRepository implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 3 * 3600;

    public function __construct(public string $slug)
    {
        $this->onConnection(BackupQueue::connection());
        $this->onQueue('backups');
    }

    public function handle(): void
    {
        $site = new BackupSite;
        $site->slug = $this->slug;

        $restic = new Restic($site, new Shell);
        try {
            $restic->destroyRepository();
        } finally {
            $restic->close();
        }
    }
}
