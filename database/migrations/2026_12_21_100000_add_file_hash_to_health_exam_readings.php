<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Impressão digital (sha256) do arquivo de cada laudo enviado: quem sobe os exames de cinco anos de uma vez manda o mesmo arquivo duas vezes
 * sem perceber, e cada leitura é uma chamada paga. Só o hash fica (nunca o conteúdo), e a linha da leitura continua depois de salva ou
 * descartada, então o aviso de repetido vale para sempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_exam_readings', function (Blueprint $table): void {
            $table->string('file_hash', 64)->nullable()->after('original_filename');
            $table->index(['member_id', 'file_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('health_exam_readings', function (Blueprint $table): void {
            $table->dropIndex(['member_id', 'file_hash']);
            $table->dropColumn('file_hash');
        });
    }
};
