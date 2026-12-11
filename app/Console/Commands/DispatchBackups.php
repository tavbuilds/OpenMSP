<?php

namespace App\Console\Commands;

use App\Backups\BackupSettings;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Jobs\RunBackup;
use App\Models\BackupSite;
use Illuminate\Console\Command;

/**
 * Runs every minute. Queues the nightly backup of each site whose time has
 * come and that has no scheduled run yet today, so a server that was down
 * at 03:00 catches up when it is back.
 */
class DispatchBackups extends Command
{
    protected $signature = 'backups:dispatch';

    protected $description = 'Queue the scheduled WordPress backups that are due.';

    public function handle(): int
    {
        if (! BackupSettings::configured()) {
            return self::SUCCESS;
        }

        $queued = 0;
        BackupSite::query()->where('enabled', true)->each(function (BackupSite $site) use (&$queued): void {
            if (! $site->isDue()) {
                return;
            }

            // Something already waiting or running for this site: let it be.
            if ($site->runs()->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])->exists()) {
                return;
            }

            $run = $site->runs()->create([
                'trigger' => BackupTrigger::Scheduled,
                'status' => BackupStatus::Queued,
            ]);
            RunBackup::dispatch($run);
            $queued++;
        });

        if ($queued > 0) {
            $this->info($queued.' backup(s) queued.');
        }

        return self::SUCCESS;
    }
}
