<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dados públicos de mercado, iguais para todo mundo (sem perfil): CDI do dia e IPCA mensal (Banco Central) e a cota de fechamento de cada mês dos
 * fundos que alguém cadastrou (CVM). Servem à estimativa de rendimento dos objetivos ligados a investimentos pós-fixados e a fundos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cdi_rates', function (Blueprint $table) {
            $table->id();
            $table->date('rate_date');
            // Taxa do dia, em % (0.050788) e a equivalente ao ano com 252 dias úteis, em % (13.65).
            $table->decimal('daily_percent', 10, 6);
            $table->decimal('annual_percent', 8, 4);
            $table->string('source', 30);
            $table->timestamps();

            $table->unique('rate_date');
        });

        Schema::create('ipca_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('ref_year');
            $table->unsignedTinyInteger('ref_month');
            // Variação do IPCA no mês, em % (pode ser negativa).
            $table->decimal('monthly_percent', 6, 2);
            $table->string('source', 30);
            $table->timestamps();

            $table->unique(['ref_year', 'ref_month']);
        });

        Schema::create('fund_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('fund_cnpj', 14);
            // Fundo com subclasses tem uma cota por subclasse; o resto usa '' (o histórico escolhe a série com mais meses).
            $table->string('subclass', 40)->default('');
            $table->unsignedSmallInteger('ref_year');
            $table->unsignedTinyInteger('ref_month');
            // O último dia com cota no mês e o valor dela (a "cota de fechamento" do mês).
            $table->date('quote_date');
            $table->decimal('quota', 22, 10);
            $table->timestamps();

            // Uma cota por mês por série: a rotina e o job podem rodar de novo, ou juntos, sem duplicar.
            $table->unique(['fund_cnpj', 'subclass', 'ref_year', 'ref_month']);
            $table->index('fund_cnpj');
        });

        Schema::table('investment_records', function (Blueprint $table) {
            // CNPJ do fundo (14 dígitos): dado público, usado para buscar o histórico de cotas na CVM.
            $table->string('fund_cnpj', 14)->nullable()->after('return_rate_type');
        });
    }

    public function down(): void
    {
        Schema::table('investment_records', function (Blueprint $table) {
            $table->dropColumn('fund_cnpj');
        });
        Schema::dropIfExists('fund_quotes');
        Schema::dropIfExists('ipca_rates');
        Schema::dropIfExists('cdi_rates');
    }
};
