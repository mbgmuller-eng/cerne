<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quando sai o resultado do exame. A data só é perguntada depois que o exame é confirmado como feito.
 *
 * Exame de um pedido guarda a própria data (os resultados podem sair separados). Exame marcado direto na Agenda, sem pedido, guarda no compromisso,
 * que também aponta para o resultado quando ele é guardado (sem isso o compromisso esperaria o resultado para sempre).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_exam_items', function (Blueprint $table): void {
            $table->date('result_expected_on')->nullable()->after('appointment_id');
            $table->boolean('result_ready')->default(false)->after('result_expected_on');
            $table->index('result_expected_on');
        });

        Schema::table('health_appointments', function (Blueprint $table): void {
            $table->date('result_expected_on')->nullable()->after('status_at');
            $table->boolean('result_ready')->default(false)->after('result_expected_on');
            $table->foreignUuid('result_report_id')->nullable()->after('result_ready')->constrained('health_exam_reports')->nullOnDelete();
            $table->index('result_expected_on');
        });

        // O compromisso sem pedido de onde veio o envio do laudo.
        Schema::table('health_exam_readings', function (Blueprint $table): void {
            $table->foreignUuid('appointment_id')->nullable()->after('request_id')->constrained('health_appointments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('health_exam_readings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('appointment_id');
        });

        Schema::table('health_appointments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('result_report_id');
            $table->dropIndex(['result_expected_on']);
            $table->dropColumn(['result_expected_on', 'result_ready']);
        });

        Schema::table('health_exam_items', function (Blueprint $table): void {
            $table->dropIndex(['result_expected_on']);
            $table->dropColumn(['result_expected_on', 'result_ready']);
        });
    }
};
