<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Três coisas que a conta fixa não sabia:
 * - `starts_on`: desde quando a conta existe. Sem isso, abrir um mês passado em Contas fixas gerava o vencimento dele (e a conta no cartão ainda lançava a
 *   compra na fatura daquele mês). Conta antiga recebe o primeiro dia do mês em que foi cadastrada;
 * - `interval_count`: o "N" da recorrência "a cada N meses" / "a cada N dias";
 * - `fixed_bill_payments.expense_generated`: diz se a despesa ligada ao vencimento foi criada pelo próprio "Pagar" (desfazer o pagamento a exclui) ou se era um
 *   lançamento que já existia e foi conciliado (desfazer só solta a ligação). Lançamento antigo é marcado pelo que se vê: a despesa nasceu junto com o pagamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_bills', function (Blueprint $table) {
            $table->date('starts_on')->nullable()->after('due_month');
            $table->unsignedSmallInteger('interval_count')->nullable()->after('starts_on');
        });

        Schema::table('fixed_bill_payments', function (Blueprint $table) {
            $table->boolean('expense_generated')->default(false)->after('expense_id');
        });

        DB::table('fixed_bills')->whereNull('debt_id')->update([
            'starts_on' => DB::raw("DATE_FORMAT(created_at, '%Y-%m-01')"),
        ]);

        DB::statement(
            'UPDATE fixed_bill_payments p JOIN expense_records e ON e.id = p.expense_id '
            .'SET p.expense_generated = 1 '
            .'WHERE p.debt_installment_id IS NULL AND ABS(TIMESTAMPDIFF(SECOND, e.created_at, p.updated_at)) <= 10'
        );
    }

    public function down(): void
    {
        Schema::table('fixed_bill_payments', function (Blueprint $table) {
            $table->dropColumn('expense_generated');
        });

        Schema::table('fixed_bills', function (Blueprint $table) {
            $table->dropColumn(['starts_on', 'interval_count']);
        });
    }
};
