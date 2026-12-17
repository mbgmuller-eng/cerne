<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** De onde vem o rendimento que o objetivo considera ao calcular quanto guardar e em quanto tempo chega. */
enum GoalReturnSource: string
{
    use HasOptions;

    case None = 'none';
    case Manual = 'manual';
    case Investment = 'investment';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Sem rendimento (só o que eu guardar)',
            self::Manual => 'Uma taxa que eu informar',
            self::Investment => 'A taxa do investimento ligado',
        };
    }
}
