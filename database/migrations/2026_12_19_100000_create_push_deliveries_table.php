<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada tentativa de entrega de push a um aparelho: chegou, falhou ou o aparelho não existe mais. Só o que é técnico (tipo do aviso e resultado):
 * nunca o texto do aviso nem o endereço do aparelho. Alimenta a tela de administrador e dá a resposta de "o push está chegando?".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 60);
            // sent | failed | expired
            $table->string('status', 10);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
    }
};
