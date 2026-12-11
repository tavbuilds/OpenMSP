<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum SftpAuth: string implements HasLabel
{
    case Password = 'password';
    case Key = 'key';

    public function getLabel(): string
    {
        return match ($this) {
            self::Password => __('Password'),
            self::Key => __('Private key'),
        };
    }
}
