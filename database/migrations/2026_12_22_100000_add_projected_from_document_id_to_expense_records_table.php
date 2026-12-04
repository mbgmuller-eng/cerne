<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Parcela criada de antemão pela importação de uma fatura de cartão (as parcelas restantes de uma compra parcelada).
     * Guarda de qual importação ela veio; enquanto estiver preenchida, a fatura do banco ainda não trouxe essa parcela.
     * Quando a fatura chega, a linha dela "toma" o lançamento (source_document_id) em vez de criar outro, e a marca sai.
     * Sem chave estrangeira de propósito: apagar o registro da importação não pode levar o lançamento junto.
     */
    public function up(): void
    {
        Schema::table('expense_records', function (Blueprint $table) {
            $table->char('projected_from_document_id', 36)->nullable()->after('source_document_id');
            $table->index(['credit_card_id', 'installment_number'], 'expense_records_card_installment_idx');
        });
    }

    public function down(): void
    {
        Schema::table('expense_records', function (Blueprint $table) {
            $table->dropIndex('expense_records_card_installment_idx');
            $table->dropColumn('projected_from_document_id');
        });
    }
};
