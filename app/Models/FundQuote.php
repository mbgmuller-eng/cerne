<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Cota de fechamento de um mês de um fundo, vinda da CVM (dados abertos) só para os CNPJs que alguém cadastrou. Dado público, sem dono. */
#[Fillable(['fund_cnpj', 'subclass', 'ref_year', 'ref_month', 'quote_date', 'quota'])]
class FundQuote extends Model
{
    protected function casts(): array
    {
        return ['quote_date' => 'date', 'quota' => 'decimal:10'];
    }
}
