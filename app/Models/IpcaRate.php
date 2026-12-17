<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** IPCA de um mês (% no mês), buscado no Banco Central pela rotina `indices-de-mercado`. Dado público, sem dono. */
#[Fillable(['ref_year', 'ref_month', 'monthly_percent', 'source'])]
class IpcaRate extends Model
{
    protected function casts(): array
    {
        return ['monthly_percent' => 'decimal:2'];
    }
}
