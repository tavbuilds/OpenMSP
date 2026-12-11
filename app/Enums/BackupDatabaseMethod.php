<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum BackupDatabaseMethod: string implements HasLabel
{
    /** A short-lived PHP script, uploaded over SFTP and called over HTTPS. */
    case Agent = 'agent';
    /** mysqldump and mysql over SSH, with the SFTP login. */
    case Ssh = 'ssh';

    public function getLabel(): string
    {
        return match ($this) {
            self::Agent => __('Temporary PHP script (works on almost every host)'),
            self::Ssh => __('SSH (mysqldump on the server)'),
        };
    }
}
