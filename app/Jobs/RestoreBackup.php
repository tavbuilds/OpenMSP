<?php

namespace App\Jobs;

use App\Backups\RestoreRunner;
use App\Enums\BackupStatus;
use App\Models\BackupRestore;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RestoreBackup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 30;

    public int $maxExceptions = 1;

    public int $timeout = 7 * 3600;

    public bool $failOnTimeout = true;

    public function __construct(public BackupRestore $restore)
    {
        $this->onConnection(BackupQueue::connection());
        $this->onQueue('backups');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [BackupQueue::lock($this->restore->backup_site_id)];
    }

    public function handle(RestoreRunner $runner): void
    {
        $restore = $this->restore->fresh();
        if ($restore === null || $restore->status !== BackupStatus::Queued) {
            return;
        }

        $restore = $runner->run($restore);

        if ($restore->user) {
            $notification = Notification::make()
                ->title($restore->status === BackupStatus::Success
                    ? __('Restore of :site finished', ['site' => $restore->site->name])
                    : __('Restore of :site failed', ['site' => $restore->site->name]))
                ->body($restore->error);
            ($restore->status === BackupStatus::Success ? $notification->success() : $notification->danger())
                ->sendToDatabase($restore->user);
        }
    }

    public function failed(?Throwable $e): void
    {
        $restore = $this->restore->fresh();
        if ($restore && ! $restore->status->isFinished()) {
            $restore->forceFill([
                'status' => BackupStatus::Failed,
                'error' => $e?->getMessage() ?: 'The job stopped.',
                'finished_at' => now(),
            ])->save();
        }
    }
}
