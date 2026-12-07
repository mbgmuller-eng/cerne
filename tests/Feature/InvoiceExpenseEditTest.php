<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\MemberRole;
use App\Livewire\Accounts\InvoiceShow;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\FinancialProfile;
use App\Models\InstallmentGroup;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\InvoiceService;
use App\Support\ProfileContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Na tela da fatura dá para editar, mover e excluir lançamentos (menos na fatura paga), excluir a fatura que ficou vazia, e a
 * fatura criada depois do fechamento já nasce fechada.
 */
class InvoiceExpenseEditTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private ProfileMember $membro;

    private CreditCard $cartao;

    private ExpenseCategory $categoria;

    private ExpenseSubcategory $subcategoria;

    protected function setUp(): void
    {
        parent::setUp();

        // Hoje: 07/12/2026. Cartão fecha dia 25 e vence dia 10: a fatura 11/2026 fechou e a 12/2026 recebe compras.
        $this->travelTo('2026-12-07 10:00:00');

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id, 'role' => MemberRole::Primary]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $this->membro);

        $this->cartao = CreditCard::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')
            ->create(['card_name' => 'American Express', 'closing_day' => 25, 'due_day' => 10]);
        $this->categoria = ExpenseCategory::factory()->create(['name' => 'Encargos', 'necessity' => null]);
        $this->subcategoria = ExpenseSubcategory::createCustom($this->categoria, 'Juros');
    }

    private function fatura(int $ano, int $mes): CreditCardInvoice
    {
        return app(InvoiceService::class)->ensureInvoice($this->cartao, $ano, $mes);
    }

    private function despesa(CreditCardInvoice $fatura, string $nome, string $valor, string $data, array $extra = []): ExpenseRecord
    {
        $despesa = ExpenseRecord::create($extra + [
            'profile_id' => $this->perfil->id, 'member_id' => $this->membro->id, 'description' => $nome,
            'necessity' => 'essential', 'category_id' => $this->categoria->id, 'subcategory_id' => $this->subcategoria->id,
            'amount' => $valor, 'expense_date' => $data, 'credit_card_id' => $this->cartao->id, 'credit_card_invoice_id' => $fatura->id,
        ]);
        app(InvoiceService::class)->recalculateTotal($fatura);

        return $despesa;
    }

    private function pagar(CreditCardInvoice $fatura): void
    {
        $fatura->update(['status' => InvoiceStatus::Paid, 'paid_at' => '2026-12-07', 'paid_amount' => $fatura->total_amount]);
    }

    public function test_a_fatura_criada_depois_do_fechamento_nasce_fechada_ou_vencida(): void
    {
        self::assertSame(InvoiceStatus::Overdue, $this->fatura(2026, 10)->status);
        self::assertSame(InvoiceStatus::Closed, $this->fatura(2026, 11)->status);
        self::assertSame(InvoiceStatus::Open, $this->fatura(2026, 12)->status);
        self::assertSame(InvoiceStatus::Open, $this->fatura(2027, 1)->status);
    }

    public function test_no_dia_do_fechamento_ainda_esta_aberta(): void
    {
        $this->travelTo('2026-11-25 23:00:00');

        self::assertSame(InvoiceStatus::Open, $this->fatura(2026, 11)->status);
    }

    public function test_edita_o_lancamento_e_o_total_acompanha(): void
    {
        $fatura = $this->fatura(2026, 11);
        $despesa = $this->despesa($fatura, 'Encargos', '92.07', '2026-11-15');
        $this->despesa($fatura, 'IOF diário', '17.66', '2026-11-15');

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura->fresh()])
            ->call('edit', $despesa->id)
            ->assertSet('editAmount', '92.07')
            ->assertSet('editInvoice', '2026-11')
            ->set('editDescription', 'Encargos rotativos')
            ->set('editAmount', '100.00')
            ->set('editNotes', 'Conferido')
            ->set('editNewSubcategory', 'Rotativo')
            ->assertSee('O total desta fatura passa a R$ 117,66.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showEditForm', false)
            ->assertSee('Lançamento atualizado.');

        $despesa->refresh();
        self::assertSame('Encargos rotativos', $despesa->description);
        self::assertSame('100.00', $despesa->amount);
        self::assertSame('Conferido', $despesa->notes);
        self::assertSame('Rotativo', $despesa->subcategory()->value('name'));
        self::assertSame('117.66', $fatura->fresh()->total_amount);
    }

    public function test_mover_para_outra_fatura_leva_o_lancamento_e_recalcula_as_duas(): void
    {
        $origem = $this->fatura(2026, 11);
        $despesa = $this->despesa($origem, 'Mercado', '50.00', '2026-11-15');

        Livewire::test(InvoiceShow::class, ['invoice' => $origem->fresh()])
            ->call('edit', $despesa->id)
            ->set('editInvoice', '2026-12')
            ->assertSee('Sai desta fatura, que passa a R$ 0,00, e entra na que vence em 10/01/2027.')
            ->assertSee('A data vira 15/12/2026')
            ->call('save')
            ->assertHasNoErrors();

        $destino = CreditCardInvoice::query()->where('year', 2026)->where('month', 12)->sole();
        $despesa->refresh();

        self::assertSame($destino->id, $despesa->credit_card_invoice_id);
        self::assertSame('2026-12-15', $despesa->expense_date->toDateString());
        self::assertSame(12, $despesa->month);
        self::assertSame('50.00', $destino->total_amount);
        self::assertSame('0.00', $origem->fresh()->total_amount);
    }

    public function test_mudar_so_a_data_nao_troca_a_fatura(): void
    {
        $fatura = $this->fatura(2026, 11);
        $despesa = $this->despesa($fatura, 'Mercado', '50.00', '2026-11-15');

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura->fresh()])
            ->call('edit', $despesa->id)
            ->set('editDate', '2026-08-02')
            ->call('save')
            ->assertHasNoErrors();

        self::assertSame($fatura->id, $despesa->fresh()->credit_card_invoice_id);
        self::assertSame('2026-08-02', $despesa->fresh()->expense_date->toDateString());
    }

    public function test_estorno_continua_negativo_e_dispensa_categoria(): void
    {
        $fatura = $this->fatura(2026, 11);
        $estorno = $this->despesa($fatura, 'Contestação', '-10.00', '2026-11-10', ['is_refund' => true, 'necessity' => null, 'category_id' => null, 'subcategory_id' => null]);

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura->fresh()])
            ->call('edit', $estorno->id)
            ->assertSet('editAmount', '10.00')
            ->set('editAmount', '12.50')
            ->call('save')
            ->assertHasNoErrors();

        self::assertSame('-12.50', $estorno->fresh()->amount);
        self::assertNull($estorno->fresh()->necessity);
        self::assertSame('-12.50', $fatura->fresh()->total_amount);
    }

    public function test_sem_subcategoria_nao_salva(): void
    {
        $fatura = $this->fatura(2026, 11);
        $despesa = $this->despesa($fatura, 'Sem sub', '20.00', '2026-11-10', ['subcategory_id' => null]);

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura->fresh()])
            ->call('edit', $despesa->id)
            ->set('editAmount', '25.00')
            ->call('save')
            ->assertHasErrors('editSubcategoryId');

        self::assertSame('20.00', $despesa->fresh()->amount);
    }

    public function test_exclui_o_lancamento_e_o_grupo_que_ficou_sem_parcela(): void
    {
        $fatura = $this->fatura(2026, 11);
        $grupo = InstallmentGroup::create([
            'profile_id' => $this->perfil->id, 'credit_card_id' => $this->cartao->id,
            'description' => 'Parcelamento', 'total_amount' => '7505.28', 'total_installments' => 12,
            'installment_amount' => '625.44', 'first_installment_date' => '2026-01-15',
        ]);
        $despesa = $this->despesa($fatura, 'Parcelamento (11/12)', '625.44', '2026-11-15', ['installment_group_id' => $grupo->id, 'installment_number' => 11]);
        $this->despesa($fatura, 'IOF', '1.86', '2026-11-15');

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura->fresh()])
            ->call('delete', $despesa->id)
            ->assertHasNoErrors()
            ->assertSee('Lançamento excluído.');

        self::assertNull(ExpenseRecord::query()->find($despesa->id));
        self::assertNull(InstallmentGroup::query()->find($grupo->id));
        self::assertSame('1.86', $fatura->fresh()->total_amount);
    }

    public function test_fatura_paga_nao_deixa_editar_excluir_nem_receber_lancamento(): void
    {
        $paga = $this->fatura(2026, 10);
        $presa = $this->despesa($paga, 'Presa', '30.00', '2026-10-10');
        $this->pagar($paga->fresh());

        Livewire::test(InvoiceShow::class, ['invoice' => $paga->fresh()])
            ->assertSee('Fatura paga')
            ->call('edit', $presa->id)
            ->assertSet('showEditForm', false)
            ->call('delete', $presa->id);

        self::assertNotNull(ExpenseRecord::query()->find($presa->id));

        $aberta = $this->fatura(2026, 12);
        $livre = $this->despesa($aberta, 'Livre', '40.00', '2026-12-01');

        Livewire::test(InvoiceShow::class, ['invoice' => $aberta->fresh()])
            ->call('edit', $livre->id)
            ->set('editInvoice', '2026-10')
            ->call('save')
            ->assertHasErrors('editInvoice');

        self::assertSame($aberta->id, $livre->fresh()->credit_card_invoice_id);
    }

    public function test_lancamento_de_outra_fatura_nao_e_encontrado(): void
    {
        $fatura = $this->fatura(2026, 11);
        $outra = $this->despesa($this->fatura(2026, 12), 'De outra', '10.00', '2026-12-01');

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura])->call('delete', $outra->id)->assertNotFound();

        self::assertNotNull(ExpenseRecord::query()->find($outra->id));
    }

    public function test_exclui_a_fatura_vazia_e_nunca_a_que_tem_lancamento(): void
    {
        $vazia = $this->fatura(2026, 1);
        $cheia = $this->fatura(2026, 11);
        $this->despesa($cheia, 'Mercado', '50.00', '2026-11-15');

        Livewire::test(InvoiceShow::class, ['invoice' => $cheia->fresh()])
            ->assertDontSee('Excluir fatura vazia')
            ->call('deleteInvoice');

        self::assertNotNull(CreditCardInvoice::query()->find($cheia->id));

        Livewire::test(InvoiceShow::class, ['invoice' => $vazia])
            ->assertSee('Excluir fatura vazia')
            ->call('deleteInvoice')
            ->assertRedirect(route('invoices.show', $cheia));

        self::assertNull(CreditCardInvoice::query()->find($vazia->id));
    }
}
