<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Used by backup runs and by restores. */
enum BackupStatus: string implements HasColor, HasLabel
{
    case Queued = 'queued';
    case Running = 'running';
    case Success = 'success';
    /** The snapshot exists, but something on the way needs a look. */
    case Warning = 'warning';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Success => __('Succeeded'),
            self::Warning => __('Succeeded with warnings'),
            self::Failed => __('Failed'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Queued => 'gray',
            self::Running => 'info',
            self::Success => 'success',
            self::Warning => 'warning',
            self::Failed => 'danger',
        };
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::Success, self::Warning, self::Failed], true);
    }
}
