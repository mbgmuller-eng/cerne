<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // De onde vem o rendimento esperado do objetivo (nenhum, taxa informada ou taxa do investimento ligado) e, na taxa informada, o valor ao mês.
        // Nenhum = como sempre foi: só o que a pessoa guarda, sem rendimento.
        Schema::table('goals', function (Blueprint $table): void {
            $table->string('return_source', 12)->default('none')->after('installment_amount');
            $table->decimal('return_monthly_rate', 8, 4)->nullable()->after('return_source');
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table): void {
            $table->dropColumn(['return_source', 'return_monthly_rate']);
        });
    }
};
