<?php

namespace App\Console\Commands;

use App\Backups\DownloadBuilder;
use Illuminate\Console\Command;

class PruneBackupDownloads extends Command
{
    protected $signature = 'backups:prune-downloads';

    protected $description = 'Delete backup downloads older than 24 hours.';

    public function handle(): int
    {
        $this->info(DownloadBuilder::prune().' download(s) removed.');

        return self::SUCCESS;
    }
}
