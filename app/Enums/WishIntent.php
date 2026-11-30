<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum WishIntent: string
{
    use HasOptions;

    case Return = 'return';
    case Start = 'start';
    case Future = 'future';

    public function label(): string
    {
        return match ($this) {
            self::Return => 'Quero voltar a fazer',
            self::Start => 'Quero começar',
            self::Future => 'Quero fazer no futuro',
        };
    }
}
