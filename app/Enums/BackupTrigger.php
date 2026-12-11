<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum BackupTrigger: string implements HasLabel
{
    case Scheduled = 'scheduled';
    case Manual = 'manual';
    case PreRestore = 'pre_restore';

    public function getLabel(): string
    {
        return match ($this) {
            self::Scheduled => __('Scheduled'),
            self::Manual => __('Manual'),
            self::PreRestore => __('Before restore'),
        };
    }
}
