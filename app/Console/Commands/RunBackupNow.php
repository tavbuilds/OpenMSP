<?php

namespace App\Console\Commands;

use App\Backups\BackupRunner;
use App\Enums\BackupTrigger;
use App\Models\BackupSite;
use Illuminate\Console\Command;

class RunBackupNow extends Command
{
    protected $signature = 'backups:run {site : id or slug}';

    protected $description = 'Back up one WordPress site now, in this process.';

    public function handle(BackupRunner $runner): int
    {
        $key = (string) $this->argument('site');
        $site = BackupSite::query()->where('slug', $key)->orWhere('id', ctype_digit($key) ? (int) $key : 0)->first();
        if ($site === null) {
            $this->error('No backup site '.$key.'.');

            return self::FAILURE;
        }

        $run = $runner->start($site, BackupTrigger::Manual);
        $this->line((string) $run->log);

        return $run->status->value === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
