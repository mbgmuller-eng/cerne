<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta Selic (% ao ano) de cada dia, buscada no Banco Central pela rotina `selic`. É dado público de mercado, igual para todo mundo.
 * Serve ao valor necessário do objetivo de aposentadoria, que usa o rendimento mensal equivalente a essa taxa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('selic_rates', function (Blueprint $table) {
            $table->id();
            $table->date('rate_date');
            // Meta Selic em % ao ano (13.75 = 13,75% a.a.).
            $table->decimal('annual_percent', 7, 4);
            $table->string('source', 30);
            $table->timestamps();

            // Uma taxa por dia: a rotina pode rodar de novo (ou duas vezes ao mesmo tempo) sem duplicar.
            $table->unique('rate_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('selic_rates');
    }
};
