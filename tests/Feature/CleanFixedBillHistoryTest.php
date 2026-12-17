<?php

namespace Tests\Feature;

use App\Enums\FixedBillPaymentStatus;
use App\Enums\Necessity;
use App\Enums\RecurrenceType;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\FinancialProfile;
use App\Models\FixedBill;
use App\Models\FixedBillPayment;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\FixedBillService;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A limpeza do que a navegação em meses passados gerou (o caso real: conta no cartão cadastrada em 12/11 que ganhou vencimentos de julho a outubro, lançados
 * sozinhos nas faturas). Hoje é 17/12/2026.
 */
class CleanFixedBillHistoryTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private CreditCard $cartao;

    private FixedBill $azos;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pt_BR');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17 09:00:00'));

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $membro);

        $this->cartao = CreditCard::factory()->for($this->perfil, 'profile')->create(['closing_day' => 20, 'due_day' => 28]);
        $categoria = ExpenseCategory::factory()->create(['necessity' => null]);

        // A conta como era antes desta correção: sem início, por isso gerou os meses de trás.
        $this->azos = FixedBill::factory()->for($this->perfil, 'profile')->create([
            'name' => 'Azos', 'amount' => '88.78', 'due_day' => 11, 'necessity' => Necessity::Essential,
            'category_id' => $categoria->id, 'credit_card_id' => $this->cartao->id, 'member_id' => $membro->id, 'starts_on' => null,
        ]);

        $servico = app(FixedBillService::class);

        foreach ([[2026, 7], [2026, 8], [2026, 9], [2026, 10], [2026, 11], [2026, 12], [2027, 1]] as [$ano, $mes]) {
            $servico->generateForMonth($ano, $mes);
        }

        $servico->runDailyMaintenance();

        // Cadastrada em novembro: é o mês em que a conta passa a começar.
        $this->azos->update(['starts_on' => '2026-11-01']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function vencimentos(): array
    {
        return FixedBillPayment::query()->where('fixed_bill_id', $this->azos->id)->orderBy('due_date')->pluck('status', 'due_date')
            ->mapWithKeys(fn ($status, $data) => [substr((string) $data, 0, 10) => $status->value])->all();
    }

    public function test_a_simulacao_nao_grava_nada(): void
    {
        $antes = ['v' => FixedBillPayment::query()->count(), 'd' => ExpenseRecord::query()->count(), 'f' => CreditCardInvoice::query()->count()];
        $this->assertGreaterThan(0, $antes['d'], 'o cenário parte de lançamentos que a navegação gerou');

        $this->artisan('cerne:clean-fixed-bill-history')->assertSuccessful();

        $this->assertSame($antes, ['v' => FixedBillPayment::query()->count(), 'd' => ExpenseRecord::query()->count(), 'f' => CreditCardInvoice::query()->count()]);
    }

    public function test_aplicar_tira_o_que_veio_antes_do_inicio_e_refaz_as_faturas(): void
    {
        $this->assertSame(['2026-07-11', '2026-08-11', '2026-09-11', '2026-10-11', '2026-11-11', '2026-12-11', '2027-01-11'], array_keys($this->vencimentos()));
        $totalAntes = ExpenseRecord::query()->count();
        $this->assertSame(6, $totalAntes, 'julho a dezembro foram lançados no cartão');

        $this->artisan('cerne:clean-fixed-bill-history --apply')->assertSuccessful();

        $this->assertSame(['2026-11-11', '2026-12-11', '2027-01-11'], array_keys($this->vencimentos()), 'só novembro em diante fica');

        $despesas = ExpenseRecord::query()->orderBy('expense_date')->pluck('expense_date')->map(fn ($d) => $d->toDateString())->all();
        $this->assertSame(['2026-11-11', '2026-12-11'], $despesas, 'as compras de julho a outubro saem das faturas');

        // Nenhuma fatura ficou vazia nem com total que não bate com os lançamentos.
        foreach (CreditCardInvoice::query()->get() as $fatura) {
            $soma = ExpenseRecord::query()->where('credit_card_invoice_id', $fatura->id)->sum('amount');
            $this->assertSame(number_format((float) $soma, 2, '.', ''), (string) $fatura->total_amount);
            $this->assertGreaterThan(0, ExpenseRecord::query()->where('credit_card_invoice_id', $fatura->id)->count(), 'fatura vazia sai');
        }
    }

    public function test_pago_a_mao_antes_do_inicio_so_e_listado(): void
    {
        $conta = FixedBill::factory()->for($this->perfil, 'profile')->create(['name' => 'Aluguel', 'due_day' => 5, 'starts_on' => '2026-12-01']);
        FixedBillPayment::withoutProfileScope()->create([
            'profile_id' => $this->perfil->id, 'fixed_bill_id' => $conta->id, 'year' => 2026, 'month' => 10, 'due_date' => '2026-10-05',
            'status' => FixedBillPaymentStatus::Paid, 'amount_paid' => '900.00', 'paid_at' => '2026-10-08',
        ]);

        $this->artisan('cerne:clean-fixed-bill-history --apply')->assertSuccessful();

        $this->assertSame(FixedBillPaymentStatus::Paid, FixedBillPayment::query()->where('fixed_bill_id', $conta->id)->sole()->status, 'quem clicou em Pagar fica para o dono decidir');
    }

    public function test_tira_o_que_passa_do_horizonte_e_a_pulada_da_exclusao(): void
    {
        $conta = FixedBill::factory()->for($this->perfil, 'profile')->create(['name' => 'Internet', 'due_day' => 5, 'starts_on' => '2026-01-01']);
        $criar = fn (string $data, FixedBillPaymentStatus $status, ?string $nota = null) => FixedBillPayment::withoutProfileScope()->create([
            'profile_id' => $this->perfil->id, 'fixed_bill_id' => $conta->id, 'year' => (int) substr($data, 0, 4), 'month' => (int) substr($data, 5, 2),
            'due_date' => $data, 'status' => $status, 'notes' => $nota,
        ]);
        $longe = $criar('2028-02-05', FixedBillPaymentStatus::Pending);
        $perto = $criar('2027-06-05', FixedBillPaymentStatus::Pending);

        $excluida = FixedBill::factory()->for($this->perfil, 'profile')->create(['name' => 'Antiga', 'due_day' => 5, 'starts_on' => '2026-01-01', 'is_active' => false]);
        $passada = FixedBillPayment::withoutProfileScope()->create(['profile_id' => $this->perfil->id, 'fixed_bill_id' => $excluida->id, 'year' => 2026, 'month' => 8, 'due_date' => '2026-08-05', 'status' => FixedBillPaymentStatus::Skipped, 'notes' => 'Conta fixa excluída']);
        $futura = FixedBillPayment::withoutProfileScope()->create(['profile_id' => $this->perfil->id, 'fixed_bill_id' => $excluida->id, 'year' => 2027, 'month' => 2, 'due_date' => '2027-02-05', 'status' => FixedBillPaymentStatus::Skipped, 'notes' => 'Conta fixa excluída']);
        $excluida->forceFill(['updated_at' => '2026-12-05 10:00:00'])->saveQuietly();

        $this->artisan('cerne:clean-fixed-bill-history --apply')->assertSuccessful();

        $this->assertNull(FixedBillPayment::withoutProfileScope()->find($longe->id));
        $this->assertNotNull(FixedBillPayment::withoutProfileScope()->find($perto->id));
        $this->assertNotNull(FixedBillPayment::withoutProfileScope()->find($passada->id), 'antes do mês da exclusão fica');
        $this->assertNull(FixedBillPayment::withoutProfileScope()->find($futura->id), 'do mês da exclusão em diante some');
    }

    public function test_rodar_de_novo_nao_muda_nada(): void
    {
        $this->artisan('cerne:clean-fixed-bill-history --apply')->assertSuccessful();
        $estado = [$this->vencimentos(), ExpenseRecord::query()->count(), CreditCardInvoice::query()->count()];

        $this->artisan('cerne:clean-fixed-bill-history --apply')->assertSuccessful();

        $this->assertSame($estado, [$this->vencimentos(), ExpenseRecord::query()->count(), CreditCardInvoice::query()->count()]);
    }
}
