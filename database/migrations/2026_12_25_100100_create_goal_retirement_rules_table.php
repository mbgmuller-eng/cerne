<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regra de aposentadoria de um objetivo: de onde vem o custo de vida, quanto a mais de renda a pessoa quer e que rendimento se considera.
 * O valor do objetivo (`goals.estimated_value`) passa a ser CALCULADO por essa regra (App\Services\RetirementGoalService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goal_retirement_rules', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            // Um objetivo, uma regra (índice único): salvar de novo atualiza a mesma linha.
            $table->char('goal_id', 36)->unique();
            $table->foreign('goal_id')->references('id')->on('goals')->cascadeOnDelete();

            $table->string('cost_source', 20)->default('average_total');
            $table->decimal('manual_cost', 15, 2)->nullable();
            // Quanto a mais de renda, sobre o custo de vida, para imprevistos, oportunidades e aumento de custos.
            $table->decimal('extra_percent', 6, 2)->default(0);

            $table->string('rate_source', 10)->default('selic');
            // Rendimento mensal informado, em % ao mês (0.8 = 0,8% a.m.). Só vale com rate_source = manual.
            $table->decimal('manual_monthly_rate', 8, 4)->nullable();

            // O que se tira do rendimento: imposto de renda e margem de segurança, em % do rendimento.
            $table->decimal('tax_percent', 5, 2)->default(15);
            $table->decimal('safety_percent', 5, 2)->default(10);

            // Foto do último cálculo. O custo médio depende do que a pessoa enxerga, então só é refeito com ela na tela;
            // a rotina diária só reaplica a taxa nova sobre este custo (sem contexto de perfil, sem expor nada).
            $table->decimal('base_cost', 15, 2)->nullable();
            $table->timestamp('base_cost_at')->nullable();
            $table->decimal('monthly_rate', 8, 4)->nullable();
            $table->timestamp('computed_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_retirement_rules');
    }
};
