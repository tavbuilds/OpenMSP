<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum FindingSeverity: string implements HasColor, HasLabel
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
    case Info = 'info';

    public function getLabel(): string
    {
        return match ($this) {
            self::Critical => __('Critical'),
            self::High => __('High'),
            self::Medium => __('Medium'),
            self::Low => __('Low'),
            self::Info => __('Info'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Critical => 'danger',
            self::High => 'danger',
            self::Medium => 'warning',
            self::Low => 'gray',
            self::Info => 'info',
        };
    }

    /** Higher is worse; for sorting and thresholds. */
    public function rank(): int
    {
        return match ($this) {
            self::Critical => 5,
            self::High => 4,
            self::Medium => 3,
            self::Low => 2,
            self::Info => 1,
        };
    }

    /** @return list<string> */
    public static function alerting(): array
    {
        return [self::Critical->value, self::High->value];
    }
}
