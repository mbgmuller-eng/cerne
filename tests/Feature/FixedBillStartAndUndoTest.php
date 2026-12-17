<?php

namespace Tests\Feature;

use App\Enums\FixedBillPaymentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\Necessity;
use App\Enums\RecurrenceType;
use App\Livewire\FixedBills\FixedBillsIndex;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\FinancialProfile;
use App\Models\FixedBill;
use App\Models\FixedBillPayment;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\FixedBillService;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Conta fixa: começa num mês (nada antes dele), a recorrência pode ser "a cada N meses/dias", o pagamento se desfaz, trocar a forma de pagamento
 * refaz o que já foi pago e excluir a conta apaga só o que ainda estava por vir. Hoje é 17/12/2026.
 */
class FixedBillStartAndUndoTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private ProfileMember $membro;

    private ExpenseCategory $categoria;

    private ExpenseSubcategory $subcategoria;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pt_BR');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17 09:00:00'));

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id, 'name' => 'Ana']);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $this->membro);

        $this->categoria = ExpenseCategory::factory()->create(['necessity' => null, 'name' => 'Moradia']);
        $this->subcategoria = ExpenseSubcategory::factory()->create(['category_id' => $this->categoria->id]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function servico(): FixedBillService
    {
        return app(FixedBillService::class);
    }

    private function conta(array $campos = []): FixedBill
    {
        return $this->servico()->create(array_merge([
            'name' => 'Aluguel', 'amount' => '1000.00', 'recurrence' => RecurrenceType::Monthly, 'due_day' => 10,
            'member_id' => $this->membro->id, 'necessity' => Necessity::Essential,
            'category_id' => $this->categoria->id, 'is_variable' => false,
        ], $campos));
    }

    private function conta_bancaria(string $saldo = '5000.00'): BankAccount
    {
        return BankAccount::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')->create(['current_balance' => $saldo]);
    }

    private function cartao(): CreditCard
    {
        return CreditCard::factory()->for($this->perfil, 'profile')->create(['card_name' => 'Nubank', 'closing_day' => 20, 'due_day' => 28, 'last_four_digits' => '1234']);
    }

    private function vencimentoDe(FixedBill $conta, string $data): ?FixedBillPayment
    {
        return FixedBillPayment::query()->where('fixed_bill_id', $conta->id)->whereDate('due_date', $data)->first();
    }

    // ------------------------------------------------------------------ início da conta

    public function test_conta_nova_comeca_no_mes_de_hoje_e_mes_passado_nao_gera_vencimento(): void
    {
        $conta = $this->conta();

        $this->assertSame('2026-12-01', $conta->fresh()->starts_on->toDateString());

        // Navegar para meses de antes da conta existir não pode inventar vencimento.
        foreach ([[2026, 11], [2026, 7], [2025, 8]] as [$ano, $mes]) {
            $this->assertSame(0, $this->servico()->generateForMonth($ano, $mes));
        }

        $this->assertSame(1, FixedBillPayment::query()->count());
        $this->assertSame('2026-12-10', FixedBillPayment::query()->sole()->due_date->toDateString());
    }

    public function test_mes_futuro_gera_ate_o_horizonte_e_nao_alem(): void
    {
        $this->conta();

        $this->assertSame(1, $this->servico()->generateForMonth(2027, 6));
        $this->assertSame(1, $this->servico()->generateForMonth(2027, 12));
        $this->assertSame(0, $this->servico()->generateForMonth(2028, 1), 'além de 12 meses à frente não gera');
        $this->assertSame(0, $this->servico()->generateForMonth(2028, 2));
    }

    public function test_conta_com_inicio_no_passado_gera_o_mes_passado_quando_a_pessoa_o_abre(): void
    {
        $this->conta(['starts_on' => '2026-10-01']);

        $this->assertSame(1, $this->servico()->generateForMonth(2026, 10));
        $this->assertSame(0, $this->servico()->generateForMonth(2026, 9), 'antes do início nada');
    }

    public function test_conta_no_cartao_nao_lanca_compra_em_fatura_de_mes_anterior_ao_inicio(): void
    {
        $cartao = $this->cartao();
        $this->conta(['name' => 'Streaming', 'credit_card_id' => $cartao->id, 'due_day' => 12]);

        $this->servico()->generateForMonth(2026, 8);
        $this->servico()->runDailyMaintenance();

        // Só o vencimento de dezembro (dia 12) entrou na fatura.
        $despesa = ExpenseRecord::query()->sole();
        $this->assertSame('2026-12-12', $despesa->expense_date->toDateString());
    }

    public function test_mudar_o_inicio_para_mais_tarde_tira_o_que_estava_em_aberto_antes_dele(): void
    {
        $conta = $this->conta(['starts_on' => '2026-09-01']);
        $this->servico()->generateForMonth(2026, 9);
        $this->servico()->generateForMonth(2026, 10);
        $pago = $this->vencimentoDe($conta, '2026-10-10');
        $pago->update(['status' => FixedBillPaymentStatus::Paid, 'amount_paid' => '1000.00', 'paid_at' => '2026-10-10']);

        $this->servico()->update($conta, ['starts_on' => '2026-11-01']);

        $this->assertNull($this->vencimentoDe($conta, '2026-09-10'), 'o em aberto de antes do novo início sai');
        $this->assertNotNull($this->vencimentoDe($conta, '2026-10-10'), 'o que foi pago fica');
        $this->assertNotNull($this->vencimentoDe($conta, '2026-12-10'));
    }

    // ------------------------------------------------------------------ recorrência "a cada N"

    public function test_a_cada_8_meses_cai_no_dia_a_cada_oito_meses_contados_do_inicio(): void
    {
        $conta = $this->conta(['recurrence' => RecurrenceType::EveryMonths, 'interval_count' => 8, 'due_day' => 31, 'starts_on' => '2026-06-01']);

        $dias = fn (int $ano, int $mes) => array_map(fn ($d) => $d->toDateString(), $conta->occurrencesInMonth($ano, $mes));

        $this->assertSame(['2026-06-30'], $dias(2026, 6), 'dia 31 vale como o último dia do mês curto');
        $this->assertSame([], $dias(2026, 12));
        $this->assertSame(['2027-02-28'], $dias(2027, 2));
        $this->assertSame([], $dias(2027, 5));
        $this->assertSame(['2027-10-31'], $dias(2027, 10));
        $this->assertSame([], $dias(2026, 5), 'antes do início nada');
    }

    public function test_a_cada_45_dias_conta_do_primeiro_vencimento(): void
    {
        $conta = $this->conta(['recurrence' => RecurrenceType::EveryDays, 'interval_count' => 45, 'due_day' => null, 'starts_on' => '2026-12-05']);

        $dias = fn (int $ano, int $mes) => array_map(fn ($d) => $d->toDateString(), $conta->occurrencesInMonth($ano, $mes));

        $this->assertSame(['2026-12-05'], $dias(2026, 12));
        $this->assertSame(['2027-01-19'], $dias(2027, 1));
        $this->assertSame(['2027-03-05'], $dias(2027, 3), 'janeiro 19 + 45 = 5 de março; fevereiro fica sem vencimento');
        $this->assertSame([], $dias(2027, 2));
        $this->assertSame([], $dias(2026, 11), 'antes do primeiro vencimento nada');
    }

    public function test_a_cada_n_dias_pode_cair_duas_vezes_no_mesmo_mes(): void
    {
        $conta = $this->conta(['recurrence' => RecurrenceType::EveryDays, 'interval_count' => 14, 'due_day' => null, 'starts_on' => '2026-12-01']);

        $this->assertSame(['2026-12-01', '2026-12-15', '2026-12-29'], array_map(fn ($d) => $d->toDateString(), $conta->occurrencesInMonth(2026, 12)));
    }

    public function test_rotulo_da_recorrencia_leva_o_numero(): void
    {
        $this->assertSame('A cada 8 meses', $this->conta(['recurrence' => RecurrenceType::EveryMonths, 'interval_count' => 8])->recurrenceLabel());
        $this->assertSame('A cada 45 dias', $this->conta(['recurrence' => RecurrenceType::EveryDays, 'interval_count' => 45, 'due_day' => null])->recurrenceLabel());
        $this->assertSame('Mensal', $this->conta()->recurrenceLabel());
    }

    // ------------------------------------------------------------------ desfazer o pagamento

    public function test_desfazer_pagamento_em_conta_bancaria_exclui_a_despesa_e_devolve_o_saldo(): void
    {
        $banco = $this->conta_bancaria('5000.00');
        $conta = $this->conta(['bank_account_id' => $banco->id, 'subcategory_id' => $this->subcategoria->id]);
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');

        $this->servico()->pay($vencimento);
        $this->assertSame('4000.00', $banco->fresh()->current_balance);
        $this->assertSame(1, ExpenseRecord::query()->count());
        $this->assertTrue($vencimento->fresh()->expense_generated);

        $this->servico()->unpay($vencimento->fresh());

        $this->assertSame('5000.00', $banco->fresh()->current_balance);
        $this->assertSame(0, ExpenseRecord::query()->count());

        $volta = $vencimento->fresh();
        $this->assertSame(FixedBillPaymentStatus::Overdue, $volta->status, 'a data já passou: volta como vencida');
        $this->assertNull($volta->amount_paid);
        $this->assertNull($volta->paid_at);
        $this->assertNull($volta->expense_id);
        $this->assertFalse($volta->expense_generated);
    }

    public function test_desfazer_antes_da_data_volta_como_a_pagar(): void
    {
        $conta = $this->conta(['due_day' => 28]);
        $vencimento = $this->vencimentoDe($conta, '2026-12-28');
        $this->servico()->pay($vencimento);

        $this->servico()->unpay($vencimento->fresh());

        $this->assertSame(FixedBillPaymentStatus::Pending, $vencimento->fresh()->status);
    }

    public function test_desfazer_pagamento_no_cartao_tira_a_compra_da_fatura_e_refaz_o_total(): void
    {
        $cartao = $this->cartao();
        $conta = $this->conta(['name' => 'Streaming', 'amount' => '49.90', 'credit_card_id' => $cartao->id, 'due_day' => 12]);
        $this->servico()->runDailyMaintenance();

        $vencimento = $this->vencimentoDe($conta, '2026-12-12');
        $this->assertSame(FixedBillPaymentStatus::Paid, $vencimento->status);
        $this->assertNotNull($vencimento->expense_id, 'o lançamento automático no cartão fica ligado ao vencimento');
        $fatura = CreditCardInvoice::query()->sole();
        $this->assertSame('49.90', $fatura->fresh()->total_amount);

        $this->servico()->unpay($vencimento);

        $this->assertSame(0, ExpenseRecord::query()->count());
        $this->assertSame('0.00', $fatura->fresh()->total_amount);
        $this->assertSame(FixedBillPaymentStatus::Overdue, $vencimento->fresh()->status);
    }

    public function test_pagamento_de_cartao_antigo_sem_ligacao_e_achado_pelo_que_o_pagar_lanca(): void
    {
        $cartao = $this->cartao();
        $conta = $this->conta(['name' => 'Streaming', 'amount' => '49.90', 'credit_card_id' => $cartao->id, 'due_day' => 12]);
        $this->servico()->runDailyMaintenance();
        $vencimento = $this->vencimentoDe($conta, '2026-12-12');
        // Como era antes da ligação existir.
        FixedBillPayment::withoutProfileScope()->whereKey($vencimento->id)->update(['expense_id' => null, 'expense_generated' => false]);

        $this->servico()->unpay($vencimento->fresh());

        $this->assertSame(0, ExpenseRecord::query()->count());
        $this->assertSame('0.00', CreditCardInvoice::query()->sole()->total_amount);
    }

    public function test_fatura_ja_paga_bloqueia_o_desfazer(): void
    {
        $cartao = $this->cartao();
        $conta = $this->conta(['name' => 'Streaming', 'amount' => '49.90', 'credit_card_id' => $cartao->id, 'due_day' => 12]);
        $this->servico()->runDailyMaintenance();
        $vencimento = $this->vencimentoDe($conta, '2026-12-12');
        CreditCardInvoice::query()->update(['status' => InvoiceStatus::Paid]);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->servico()->unpay($vencimento);
        } finally {
            $this->assertSame(FixedBillPaymentStatus::Paid, $vencimento->fresh()->status);
            $this->assertSame(1, ExpenseRecord::query()->count());
        }
    }

    public function test_desfazer_pagamento_conciliado_nao_apaga_o_lancamento_do_extrato(): void
    {
        $banco = $this->conta_bancaria('5000.00');
        $conta = $this->conta(['bank_account_id' => $banco->id]);
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $extrato = ExpenseRecord::factory()->create([
            'profile_id' => $this->perfil->id, 'member_id' => $this->membro->id, 'amount' => '1000.00',
            'bank_account_id' => $banco->id, 'expense_date' => '2026-12-10', 'description' => 'PIX ALUGUEL',
        ]);
        $vencimento->update(['status' => FixedBillPaymentStatus::Paid, 'amount_paid' => '1000.00', 'paid_at' => '2026-12-10', 'expense_id' => $extrato->id]);
        $saldo = $banco->fresh()->current_balance;

        $previa = $this->servico()->undoPreview($vencimento->fresh());
        $this->assertSame('conciliado', $previa['tipo']);

        $this->servico()->unpay($vencimento->fresh());

        $this->assertNotNull(ExpenseRecord::query()->find($extrato->id), 'o lançamento do extrato continua');
        $this->assertSame($saldo, $banco->fresh()->current_balance);
        $this->assertNull($vencimento->fresh()->expense_id);
    }

    public function test_desfazer_pagamento_sem_despesa_so_reabre(): void
    {
        $conta = $this->conta();
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $this->servico()->pay($vencimento);

        $this->assertSame('nada', $this->servico()->undoPreview($vencimento->fresh())['tipo']);

        $this->servico()->unpay($vencimento->fresh());

        $this->assertSame(FixedBillPaymentStatus::Overdue, $vencimento->fresh()->status);
    }

    public function test_so_desfaz_o_que_esta_pago(): void
    {
        $conta = $this->conta();

        $this->expectException(\InvalidArgumentException::class);
        $this->servico()->unpay($this->vencimentoDe($conta, '2026-12-10'));
    }

    public function test_voltar_uma_pulada_para_em_aberto(): void
    {
        $conta = $this->conta();
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $this->servico()->skip($vencimento, 'Pulada pelo usuário');

        $this->servico()->reopen($vencimento->fresh());

        $volta = $vencimento->fresh();
        $this->assertSame(FixedBillPaymentStatus::Overdue, $volta->status);
        $this->assertNull($volta->notes);
    }

    // ------------------------------------------------------------------ trocar a forma de pagamento de conta já paga

    public function test_conta_paga_sem_forma_de_pagamento_passa_a_debitar_a_conta_ao_ser_editada(): void
    {
        $conta = $this->conta();
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $this->servico()->pay($vencimento);
        $this->assertSame(0, ExpenseRecord::query()->count());

        $banco = $this->conta_bancaria('5000.00');
        $servico = $this->servico();
        $servico->update($conta, ['bank_account_id' => $banco->id]);

        $despesa = ExpenseRecord::query()->sole();
        $this->assertSame('1000.00', $despesa->amount);
        $this->assertSame($banco->id, $despesa->bank_account_id);
        $this->assertSame('2026-12-17', $despesa->expense_date->toDateString(), 'a data do lançamento é a do pagamento');
        $this->assertSame('4000.00', $banco->fresh()->current_balance);
        $this->assertSame($despesa->id, $vencimento->fresh()->expense_id);
        $this->assertSame(1, $servico->repostedPayments);
    }

    public function test_trocar_de_conta_bancaria_devolve_o_saldo_da_antiga_e_debita_a_nova(): void
    {
        $antiga = $this->conta_bancaria('5000.00');
        $nova = $this->conta_bancaria('3000.00');
        $conta = $this->conta(['bank_account_id' => $antiga->id]);
        $this->servico()->pay($this->vencimentoDe($conta, '2026-12-10'));
        $this->assertSame('4000.00', $antiga->fresh()->current_balance);

        $this->servico()->update($conta, ['bank_account_id' => $nova->id]);

        $this->assertSame('5000.00', $antiga->fresh()->current_balance);
        $this->assertSame('2000.00', $nova->fresh()->current_balance);
        $this->assertSame(1, ExpenseRecord::query()->count());
        $this->assertSame($nova->id, ExpenseRecord::query()->sole()->bank_account_id);
    }

    public function test_conta_paga_na_conta_bancaria_que_vai_para_o_cartao_sai_do_saldo_e_entra_na_fatura(): void
    {
        $banco = $this->conta_bancaria('5000.00');
        $cartao = $this->cartao();
        $conta = $this->conta(['bank_account_id' => $banco->id]);
        $this->servico()->pay($this->vencimentoDe($conta, '2026-12-10'));

        $this->servico()->update($conta, ['bank_account_id' => null, 'credit_card_id' => $cartao->id]);

        $this->assertSame('5000.00', $banco->fresh()->current_balance, 'o débito na conta é desfeito');
        $despesa = ExpenseRecord::query()->sole();
        $this->assertSame($cartao->id, $despesa->credit_card_id);
        $this->assertNull($despesa->bank_account_id);
        $this->assertSame('1000.00', CreditCardInvoice::query()->sole()->total_amount);
    }

    public function test_conta_paga_no_cartao_que_vai_para_a_conta_bancaria_sai_da_fatura_e_debita_o_saldo(): void
    {
        $banco = $this->conta_bancaria('5000.00');
        $cartao = $this->cartao();
        $conta = $this->conta(['credit_card_id' => $cartao->id]);
        // Vence dia 10 e hoje é 17: a rotina já lançou na fatura.
        $this->servico()->runDailyMaintenance();
        $this->assertSame('1000.00', CreditCardInvoice::query()->sole()->total_amount);

        $this->servico()->update($conta, ['credit_card_id' => null, 'bank_account_id' => $banco->id]);

        $this->assertSame('0.00', CreditCardInvoice::query()->sole()->total_amount);
        $despesa = ExpenseRecord::query()->sole();
        $this->assertSame($banco->id, $despesa->bank_account_id);
        $this->assertSame('4000.00', $banco->fresh()->current_balance);
    }

    public function test_pagamento_de_meses_anteriores_nao_e_refeito(): void
    {
        $banco = $this->conta_bancaria('5000.00');
        $conta = $this->conta(['starts_on' => '2026-10-01']);
        $this->servico()->generateForMonth(2026, 10);
        $this->vencimentoDe($conta, '2026-10-10')->update(['status' => FixedBillPaymentStatus::Paid, 'amount_paid' => '1000.00', 'paid_at' => '2026-10-10']);

        $this->servico()->update($conta, ['bank_account_id' => $banco->id]);

        $this->assertSame(0, ExpenseRecord::query()->count(), 'o histórico de outubro fica como estava');
        $this->assertSame('5000.00', $banco->fresh()->current_balance);
    }

    public function test_pagamento_conciliado_com_o_extrato_nao_e_refeito_e_fatura_paga_tambem_nao(): void
    {
        $antiga = $this->conta_bancaria('5000.00');
        $nova = $this->conta_bancaria('3000.00');
        $conta = $this->conta(['bank_account_id' => $antiga->id]);
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $extrato = ExpenseRecord::factory()->create([
            'profile_id' => $this->perfil->id, 'member_id' => $this->membro->id, 'amount' => '1000.00',
            'bank_account_id' => $antiga->id, 'expense_date' => '2026-12-10', 'description' => 'PIX ALUGUEL',
        ]);
        $vencimento->update(['status' => FixedBillPaymentStatus::Paid, 'amount_paid' => '1000.00', 'paid_at' => '2026-12-10', 'expense_id' => $extrato->id]);

        $servico = $this->servico();
        $servico->update($conta, ['bank_account_id' => $nova->id]);

        $this->assertSame(1, $servico->keptPayments);
        $this->assertNotNull(ExpenseRecord::query()->find($extrato->id));
        $this->assertSame($extrato->id, $vencimento->fresh()->expense_id);
        $this->assertSame('3000.00', $nova->fresh()->current_balance);
    }

    // ------------------------------------------------------------------ excluir a conta

    public function test_excluir_a_conta_apaga_o_que_estava_por_vir_e_guarda_o_historico(): void
    {
        $conta = $this->conta(['starts_on' => '2026-10-01']);
        $this->servico()->generateForMonth(2026, 10);
        $this->servico()->generateForMonth(2026, 11);
        $this->servico()->generateForMonth(2027, 1);
        $this->servico()->generateForMonth(2027, 2);
        $this->vencimentoDe($conta, '2026-10-10')->update(['status' => FixedBillPaymentStatus::Paid, 'amount_paid' => '1000.00', 'paid_at' => '2026-10-10']);
        $this->vencimentoDe($conta, '2026-11-10')->update(['status' => FixedBillPaymentStatus::Overdue]);
        $this->vencimentoDe($conta, '2027-01-10')->update(['status' => FixedBillPaymentStatus::Skipped]);

        $this->servico()->deactivate($conta);

        $this->assertFalse($conta->fresh()->is_active);
        $this->assertSame(FixedBillPaymentStatus::Paid, $this->vencimentoDe($conta, '2026-10-10')->status, 'pago fica');
        $this->assertSame(FixedBillPaymentStatus::Overdue, $this->vencimentoDe($conta, '2026-11-10')->status, 'mês anterior ao da exclusão fica como estava');
        $this->assertNull($this->vencimentoDe($conta, '2026-12-10'), 'do mês da exclusão em diante some');
        $this->assertNull($this->vencimentoDe($conta, '2027-01-10'));
        $this->assertNull($this->vencimentoDe($conta, '2027-02-10'));
        $this->assertSame(0, FixedBillPayment::query()->where('status', FixedBillPaymentStatus::Skipped)->count(), 'nada fica como "pulada"');
    }

    public function test_excluir_conta_nao_apaga_o_vencimento_ja_pago_do_mes(): void
    {
        $conta = $this->conta();
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $this->servico()->pay($vencimento);

        $this->servico()->deactivate($conta);

        $this->assertSame(FixedBillPaymentStatus::Paid, $vencimento->fresh()->status);
    }

    // ------------------------------------------------------------------ a tela

    public function test_a_tela_cadastra_conta_a_cada_8_meses_e_a_cada_45_dias(): void
    {
        $tela = Livewire::test(FixedBillsIndex::class)
            ->call('toggleBillForm')
            ->set('billName', 'Dedetização')->set('billAmount', '300')
            ->set('billRecurrence', 'every_months')->set('billIntervalCount', '8')->set('billDueDay', '15')->set('billStartMonth', '2026-12')
            ->set('billNecessity', 'essential')->set('billCategoryId', $this->categoria->id)->set('billSubcategoryId', $this->subcategoria->id)
            ->call('saveBill')
            ->assertHasNoErrors();

        $oito = FixedBill::query()->where('name', 'Dedetização')->sole();
        $this->assertSame(RecurrenceType::EveryMonths, $oito->recurrence);
        $this->assertSame(8, $oito->interval_count);
        $this->assertSame(15, $oito->due_day);
        $this->assertSame('2026-12-01', $oito->starts_on->toDateString());
        $this->assertSame('2026-12-15', FixedBillPayment::query()->where('fixed_bill_id', $oito->id)->sole()->due_date->toDateString());

        $tela->call('toggleBillForm')
            ->set('billName', 'Vacina')->set('billAmount', '120')
            ->set('billRecurrence', 'every_days')->set('billIntervalCount', '45')->set('billFirstDue', '2026-12-20')
            ->set('billNecessity', 'essential')->set('billCategoryId', $this->categoria->id)->set('billSubcategoryId', $this->subcategoria->id)
            ->call('saveBill')
            ->assertHasNoErrors();

        $dias = FixedBill::query()->where('name', 'Vacina')->sole();
        $this->assertSame(RecurrenceType::EveryDays, $dias->recurrence);
        $this->assertSame(45, $dias->interval_count);
        $this->assertNull($dias->due_day);
        $this->assertSame('2026-12-20', $dias->starts_on->toDateString());
    }

    public function test_a_tela_exige_o_intervalo_e_o_primeiro_vencimento(): void
    {
        Livewire::test(FixedBillsIndex::class)
            ->call('toggleBillForm')
            ->set('billName', 'Vacina')->set('billAmount', '120')
            ->set('billRecurrence', 'every_days')
            ->set('billNecessity', 'essential')->set('billCategoryId', $this->categoria->id)->set('billSubcategoryId', $this->subcategoria->id)
            ->call('saveBill')
            ->assertHasErrors(['billIntervalCount', 'billFirstDue'])
            ->assertSee('Informe de quanto em quanto tempo a conta se repete.');

        $this->assertSame(0, FixedBill::query()->count());
    }

    public function test_a_tela_recusa_intervalo_fora_do_limite(): void
    {
        Livewire::test(FixedBillsIndex::class)
            ->call('toggleBillForm')
            ->set('billName', 'Vacina')->set('billAmount', '120')
            ->set('billRecurrence', 'every_months')->set('billIntervalCount', '1')->set('billDueDay', '5')->set('billStartMonth', '2026-12')
            ->set('billNecessity', 'essential')->set('billCategoryId', $this->categoria->id)->set('billSubcategoryId', $this->subcategoria->id)
            ->call('saveBill')
            ->assertHasErrors(['billIntervalCount']);
    }

    public function test_a_tela_desfaz_o_pagamento_depois_de_confirmar_e_mostra_o_que_vai_acontecer(): void
    {
        $banco = $this->conta_bancaria('5000.00');
        $conta = $this->conta(['bank_account_id' => $banco->id]);
        $vencimento = $this->vencimentoDe($conta, '2026-12-10');
        $this->servico()->pay($vencimento);

        Livewire::test(FixedBillsIndex::class)
            ->assertSeeHtml('data-desfazer-pagamento')
            ->call('confirmUndo', $vencimento->id)
            ->assertSeeHtml('data-desfazer-confirmacao')
            ->assertSee('é excluído do fluxo de caixa')
            ->call('undo', $vencimento->id)
            ->assertDontSeeHtml('data-desfazer-confirmacao');

        $this->assertSame('5000.00', $banco->fresh()->current_balance);
        $this->assertSame(FixedBillPaymentStatus::Overdue, $vencimento->fresh()->status);
    }

    public function test_a_tela_edita_conta_paga_e_refaz_o_pagamento_na_nova_conta(): void
    {
        $conta = $this->conta();
        $this->servico()->pay($this->vencimentoDe($conta, '2026-12-10'));
        $banco = $this->conta_bancaria('5000.00');

        Livewire::test(FixedBillsIndex::class)
            ->call('editBill', $conta->id)
            ->set('billBankAccountId', $banco->id)
            ->assertSee('1 pagamento já feito neste mês e nos seguintes serão refeitos')
            ->set('billSubcategoryId', $this->subcategoria->id)
            ->call('saveBill')
            ->assertHasNoErrors();

        $this->assertSame('4000.00', $banco->fresh()->current_balance);
        $this->assertSame(1, ExpenseRecord::query()->count());
    }

    public function test_a_edicao_mostra_o_inicio_da_conta_e_o_recorrente_de_dias(): void
    {
        $conta = $this->conta(['recurrence' => RecurrenceType::EveryDays, 'interval_count' => 45, 'due_day' => null, 'starts_on' => '2026-12-20']);

        Livewire::test(FixedBillsIndex::class)
            ->call('editBill', $conta->id)
            ->assertSet('billRecurrence', 'every_days')
            ->assertSet('billIntervalCount', '45')
            ->assertSet('billFirstDue', '2026-12-20');
    }
}
