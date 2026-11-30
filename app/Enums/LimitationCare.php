<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** O que os programas de atividades fazem com uma limitação: a escolha é da pessoa. */
enum LimitationCare: string
{
    use HasOptions;

    /** Sugerem tirar o que mais exige da região e perguntam a dor. */
    case Care = 'care';
    /** Não mudam nada: só perguntam a dor. */
    case Watch = 'watch';

    public function label(): string
    {
        return match ($this) {
            self::Care => 'Cuidar: sugerir tirar o que mais exige',
            self::Watch => 'Só observar a dor',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Care => 'Cuidar',
            self::Watch => 'Só observar',
        };
    }
}
