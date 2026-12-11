<?php

namespace App\Jobs;

use App\Backups\Restic;
use App\Backups\Shell;
use App\Models\BackupRun;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Remove one snapshot from the Storage Box by hand. */
class ForgetSnapshot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 30;

    public int $maxExceptions = 1;

    public int $timeout = 3 * 3600;

    public function __construct(public BackupRun $run, public ?User $user = null)
    {
        $this->onConnection(BackupQueue::connection());
        $this->onQueue('backups');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [BackupQueue::lock($this->run->backup_site_id)];
    }

    public function handle(): void
    {
        $run = $this->run->fresh();
        if ($run === null || ! $run->isRestorable()) {
            return;
        }

        $restic = new Restic($run->site, new Shell);
        try {
            $restic->forget((string) $run->snapshot_id);
        } finally {
            $restic->close();
        }

        $run->forceFill(['removed_from_storage_at' => now()])->save();

        if ($this->user) {
            Notification::make()
                ->title(__('Backup :id removed from the Storage Box', ['id' => $run->shortSnapshotId()]))
                ->success()
                ->sendToDatabase($this->user);
        }
    }

    public function failed(?Throwable $e): void
    {
        if ($this->user) {
            Notification::make()
                ->title(__('Removing the backup failed'))
                ->body($e?->getMessage())
                ->danger()
                ->sendToDatabase($this->user);
        }
    }
}
