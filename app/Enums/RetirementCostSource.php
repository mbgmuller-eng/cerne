<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** De onde vem o custo de vida que a aposentadoria precisa sustentar. */
enum RetirementCostSource: string
{
    use HasOptions;

    case AverageTotal = 'average_total';
    case AverageEssential = 'average_essential';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::AverageTotal => 'Média de tudo o que gasto',
            self::AverageEssential => 'Média só dos gastos essenciais',
            self::Manual => 'Um valor que eu informar',
        };
    }

    public function isAverage(): bool
    {
        return $this !== self::Manual;
    }
}
