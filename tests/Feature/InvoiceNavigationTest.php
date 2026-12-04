<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\MemberRole;
use App\Livewire\Accounts\AccountsIndex;
use App\Livewire\Accounts\InvoiceShow;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\FinancialProfile;
use App\Models\ProfileMember;
use App\Models\User;
use App\Support\ProfileContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A tela da fatura leva às faturas anterior e seguinte do mesmo cartão (pagas, em aberto e futuras), lista as compras de cada
 * uma e deixa a futura só para leitura.
 */
class InvoiceNavigationTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private ProfileMember $membro;

    private CreditCard $cartao;

    protected function setUp(): void
    {
        parent::setUp();

        // Hoje: 12/01/2026. A fatura 01/2026 (fecha 25/01) é a que está recebendo compras.
        $this->travelTo('2026-01-12 10:00:00');

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id, 'role' => MemberRole::Primary]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $this->membro);

        $this->cartao = CreditCard::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')
            ->create(['card_name' => 'American Express', 'bank_name' => 'American Express', 'closing_day' => 25, 'due_day' => 10]);
    }

    private function fatura(int $ano, int $mes, InvoiceStatus $status, string $total): CreditCardInvoice
    {
        return CreditCardInvoice::create([
            'profile_id' => $this->perfil->id,
            'credit_card_id' => $this->cartao->id,
            'year' => $ano, 'month' => $mes,
            'closing_date' => $this->cartao->closingDateFor($ano, $mes)->toDateString(),
            'due_date' => $this->cartao->dueDateFor($ano, $mes)->toDateString(),
            'total_amount' => $total,
            'status' => $status,
            'paid_at' => $status === InvoiceStatus::Paid ? '2026-01-10' : null,
            'paid_amount' => $status === InvoiceStatus::Paid ? $total : null,
        ]);
    }

    public function test_a_faixa_lista_as_anteriores_a_aberta_e_as_futuras_com_a_situacao_de_cada_uma(): void
    {
        $this->fatura(2025, 12, InvoiceStatus::Paid, '1208.90');
        $atual = $this->fatura(2026, 1, InvoiceStatus::Open, '625.44');
        $this->fatura(2026, 2, InvoiceStatus::Open, '89.90');

        $html = Livewire::test(InvoiceShow::class, ['invoice' => $atual])->html();

        self::assertStringContainsString('data-faturas-do-cartao', $html);
        self::assertStringContainsString('data-fatura="12/2025"', $html);
        self::assertStringContainsString('data-fatura="02/2026"', $html);
        self::assertStringContainsString('Futura', $html);
        self::assertStringContainsString('Paga', $html);
        self::assertStringContainsString('aria-current="page"', $html);
    }

    public function test_as_setas_levam_a_anterior_e_a_proxima_e_ficam_sem_link_nas_pontas(): void
    {
        $anterior = $this->fatura(2025, 12, InvoiceStatus::Paid, '1208.90');
        $atual = $this->fatura(2026, 1, InvoiceStatus::Open, '625.44');
        $proxima = $this->fatura(2026, 2, InvoiceStatus::Open, '89.90');

        $meio = Livewire::test(InvoiceShow::class, ['invoice' => $atual])->html();
        self::assertStringContainsString('data-fatura-anterior', $meio);
        self::assertStringContainsString(route('invoices.show', $anterior), $meio);
        self::assertStringContainsString('data-fatura-proxima', $meio);
        self::assertStringContainsString(route('invoices.show', $proxima), $meio);

        $primeira = Livewire::test(InvoiceShow::class, ['invoice' => $anterior])->html();
        self::assertStringNotContainsString('data-fatura-anterior', $primeira);

        $ultima = Livewire::test(InvoiceShow::class, ['invoice' => $proxima])->html();
        self::assertStringNotContainsString('data-fatura-proxima', $ultima);
    }

    public function test_a_fatura_futura_e_so_leitura_e_diz_quando_fecha(): void
    {
        $this->fatura(2026, 1, InvoiceStatus::Open, '625.44');
        $futura = $this->fatura(2026, 3, InvoiceStatus::Open, '89.90');

        Livewire::test(InvoiceShow::class, ['invoice' => $futura])
            ->assertSee('Esta fatura ainda não começou a receber compras')
            ->assertSee('25/03/2026')
            ->assertDontSee('Marcar como paga');
    }

    public function test_a_fatura_em_aberto_do_ciclo_atual_nao_e_futura(): void
    {
        $atual = $this->fatura(2026, 1, InvoiceStatus::Open, '625.44');

        Livewire::test(InvoiceShow::class, ['invoice' => $atual])->assertDontSee('Esta fatura ainda não começou');
    }

    public function test_a_tela_lista_as_compras_da_fatura_com_parcela_e_estorno(): void
    {
        $fatura = $this->fatura(2026, 1, InvoiceStatus::Open, '100.00');
        $outra = $this->fatura(2026, 2, InvoiceStatus::Open, '0.00');
        $categoria = ExpenseCategory::factory()->create(['name' => 'Vestuário', 'necessity' => null]);

        foreach ([['Netshoes', '89.90', '2026-01-05', false], ['Contestação', '-10.00', '2026-01-08', true]] as [$nome, $valor, $data, $estorno]) {
            ExpenseRecord::create([
                'profile_id' => $this->perfil->id, 'member_id' => $this->membro->id, 'description' => $nome,
                'necessity' => $estorno ? null : 'essential', 'is_refund' => $estorno, 'category_id' => $estorno ? null : $categoria->id,
                'amount' => $valor, 'expense_date' => $data, 'credit_card_id' => $this->cartao->id, 'credit_card_invoice_id' => $fatura->id,
            ]);
        }

        ExpenseRecord::create([
            'profile_id' => $this->perfil->id, 'member_id' => $this->membro->id, 'description' => 'Outra fatura',
            'necessity' => 'essential', 'category_id' => $categoria->id, 'amount' => '50.00', 'expense_date' => '2026-02-05',
            'credit_card_id' => $this->cartao->id, 'credit_card_invoice_id' => $outra->id,
        ]);

        Livewire::test(InvoiceShow::class, ['invoice' => $fatura])
            ->assertSee('Netshoes')
            ->assertSee('Vestuário')
            ->assertSee('Contestação')
            ->assertSee('estorno')
            ->assertDontSee('Outra fatura');
    }

    public function test_o_cartao_sem_fatura_em_aberto_leva_para_a_ultima_fatura(): void
    {
        $paga = $this->fatura(2025, 12, InvoiceStatus::Paid, '1208.90');

        $html = Livewire::test(AccountsIndex::class)->html();

        self::assertStringContainsString('data-ver-fatura', $html);
        self::assertStringContainsString(route('invoices.show', $paga), $html);
        self::assertStringContainsString('Ver fatura de 12/2025', $html);
    }

    public function test_fatura_de_outro_perfil_continua_nao_encontrada(): void
    {
        $outroUsuario = User::factory()->create();
        $outroPerfil = FinancialProfile::factory()->create(['owner_user_id' => $outroUsuario->id]);
        $outroMembro = ProfileMember::factory()->create(['profile_id' => $outroPerfil->id, 'user_id' => $outroUsuario->id, 'role' => MemberRole::Primary]);
        $outroCartao = CreditCard::factory()->for($outroPerfil, 'profile')->for($outroMembro, 'member')->create();
        $alheia = CreditCardInvoice::withoutGlobalScopes()->create([
            'profile_id' => $outroPerfil->id, 'credit_card_id' => $outroCartao->id, 'year' => 2026, 'month' => 1,
            'closing_date' => '2026-01-25', 'due_date' => '2026-02-10', 'total_amount' => '10.00', 'status' => InvoiceStatus::Open,
        ]);

        $this->get(route('invoices.show', $alheia->id))->assertNotFound();
    }
}
