<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Meta Selic (% ao ano) de um dia. Dado público de mercado, igual para todo mundo: não pertence a perfil nenhum.
 * Quem escreve é a rotina `selic` (SelicRateService); quem lê é o cálculo da aposentadoria (RetirementGoalService).
 */
#[Fillable(['rate_date', 'annual_percent', 'source'])]
class SelicRate extends Model
{
    protected function casts(): array
    {
        return [
            'annual_percent' => 'decimal:4',
            'rate_date' => 'date',
        ];
    }
}
