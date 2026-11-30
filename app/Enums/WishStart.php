<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** Quando uma atividade desejada pode entrar na semana. O Cerne propõe quando a hora chega; quem põe é a pessoa. */
enum WishStart: string
{
    use HasOptions;

    case Now = 'now';
    case Clearance = 'clearance';
    case Date = 'date';
    case Weeks = 'weeks';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Now => 'Já',
            self::Clearance => 'Depois da liberação de um profissional',
            self::Date => 'A partir de uma data',
            self::Weeks => 'Depois de semanas cumpridas do plano',
            self::Manual => 'Quando eu pedir',
        };
    }
}
