<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum RestoreScope: string implements HasLabel
{
    case Both = 'both';
    case Files = 'files';
    case Database = 'database';

    public function getLabel(): string
    {
        return match ($this) {
            self::Both => __('Files and database'),
            self::Files => __('Files only'),
            self::Database => __('Database only'),
        };
    }

    public function files(): bool
    {
        return $this !== self::Database;
    }

    public function database(): bool
    {
        return $this !== self::Files;
    }
}
