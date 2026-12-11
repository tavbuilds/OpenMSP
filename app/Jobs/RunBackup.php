<?php

namespace App\Jobs;

use App\Backups\BackupRunner;
use App\Enums\BackupStatus;
use App\Models\BackupRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RunBackup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 30; // releases while another job holds the site lock

    public int $maxExceptions = 1;

    public int $timeout = 7 * 3600;

    public bool $failOnTimeout = true;

    public function __construct(public BackupRun $run)
    {
        $this->onConnection(BackupQueue::connection());
        $this->onQueue('backups');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [BackupQueue::lock($this->run->backup_site_id)];
    }

    public function handle(BackupRunner $runner): void
    {
        $run = $this->run->fresh();
        if ($run === null || $run->status !== BackupStatus::Queued) {
            return;
        }

        $runner->run($run);
    }

    public function failed(?Throwable $e): void
    {
        $run = $this->run->fresh();
        if ($run && ! $run->status->isFinished()) {
            $run->forceFill([
                'status' => BackupStatus::Failed,
                'error' => $e?->getMessage() ?: 'The job stopped.',
                'finished_at' => now(),
            ])->save();
            $run->site->forceFill(['last_status' => BackupStatus::Failed, 'last_run_at' => now()])->saveQuietly();
        }
    }
}
