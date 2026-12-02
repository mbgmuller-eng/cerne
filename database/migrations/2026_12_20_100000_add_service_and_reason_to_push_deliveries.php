<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Por que um envio de push não chegou. Só o domínio do serviço (ex.: fcm.googleapis.com, nunca o endereço do aparelho) e o motivo que o
 * serviço devolveu, já sem endereços e cortado: é o que separa "chave errada" de "inscrição vencida" quando o aviso de teste não aparece.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_deliveries', function (Blueprint $table): void {
            $table->string('service', 60)->nullable()->after('status');
            $table->string('reason', 200)->nullable()->after('http_status');
        });
    }

    public function down(): void
    {
        Schema::table('push_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['service', 'reason']);
        });
    }
};
