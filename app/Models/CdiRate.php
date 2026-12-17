<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** CDI do dia (% ao ano, 252 dias úteis), buscado no Banco Central pela rotina `indices-de-mercado`. Dado público de mercado, igual para todo mundo: não pertence a perfil nenhum. */
#[Fillable(['rate_date', 'daily_percent', 'annual_percent', 'source'])]
class CdiRate extends Model
{
    protected function casts(): array
    {
        return ['rate_date' => 'date', 'daily_percent' => 'decimal:6', 'annual_percent' => 'decimal:4'];
    }
}
