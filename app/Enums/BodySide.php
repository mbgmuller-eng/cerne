<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum BodySide: string
{
    use HasOptions;

    case Left = 'left';
    case Right = 'right';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Left => 'Lado esquerdo',
            self::Right => 'Lado direito',
            self::Both => 'Os dois lados',
        };
    }

    /** Para vir depois do nome da região: "Coxa, lado esquerdo". */
    public function suffix(): string
    {
        return mb_strtolower($this->label());
    }
}
