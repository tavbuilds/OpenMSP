<?php

namespace App\Console\Commands;

use App\Backups\BackupException;
use App\Backups\Scan\WordfenceFeed;
use Illuminate\Console\Command;

class UpdateWordfenceFeed extends Command
{
    protected $signature = 'backups:wordfence-update';

    protected $description = 'Download the Wordfence Intelligence vulnerability feed.';

    public function handle(WordfenceFeed $feed): int
    {
        if (! $feed->configured()) {
            return self::SUCCESS;
        }

        try {
            $this->info($feed->update().' plugins, themes and core versions with known vulnerabilities.');
        } catch (BackupException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
