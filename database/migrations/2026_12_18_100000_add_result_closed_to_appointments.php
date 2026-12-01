<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Já guardei o resultado": o exame marcado direto na Agenda pode deixar de esperar sem ser ligado a um resultado (a pessoa guardou de outro
 * jeito, ou antes de o Cerne perguntar). Quando há resultado ligado, vale `result_report_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_appointments', function (Blueprint $table): void {
            $table->boolean('result_closed')->default(false)->after('result_ready');
        });
    }

    public function down(): void
    {
        Schema::table('health_appointments', function (Blueprint $table): void {
            $table->dropColumn('result_closed');
        });
    }
};
