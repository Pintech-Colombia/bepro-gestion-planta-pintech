<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Contracts\HasTone;

enum AlertSeverity: string implements HasTone
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function label(): string
    {
        return match ($this) {
            self::Low => __('Baja'),
            self::Medium => __('Media'),
            self::High => __('Alta'),
        };
    }

    public function tone(): Tone
    {
        return match ($this) {
            self::Low => Tone::Neutral,
            self::Medium => Tone::Warning,
            self::High => Tone::Danger,
        };
    }
}
