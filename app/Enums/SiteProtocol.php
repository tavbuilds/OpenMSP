<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** How OpenMSP logs in to a customer's hosting for the files. */
enum SiteProtocol: string implements HasLabel
{
    case Sftp = 'sftp';
    /** FTP with TLS: password and files encrypted. */
    case Ftps = 'ftps';
    /** Plain FTP: the password crosses the internet readable. */
    case Ftp = 'ftp';

    public function getLabel(): string
    {
        return match ($this) {
            self::Sftp => __('SFTP (recommended)'),
            self::Ftps => __('FTPS (FTP with encryption)'),
            self::Ftp => __('FTP (unencrypted)'),
        };
    }

    public function defaultPort(): int
    {
        return $this === self::Sftp ? 22 : 21;
    }

    public function isFtp(): bool
    {
        return $this !== self::Sftp;
    }
}
