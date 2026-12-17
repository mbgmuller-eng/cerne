<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** Que rendimento mensal a aposentadoria considera. */
enum RetirementRateSource: string
{
    use HasOptions;

    case Selic = 'selic';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Selic => 'A Selic de hoje',
            self::Manual => 'Uma taxa que eu informar',
        };
    }
}
