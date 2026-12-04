<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\MemberRole;
use App\Enums\ProcessingStatus;
use App\Livewire\Documents\DocumentsIndex;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\DocumentUpload;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\FinancialProfile;
use App\Models\ProfileMember;
use App\Models\User;
use App\Support\ProfileContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Importar extrato ou fatura só vale depois de a pessoa conferir para onde vai: a fatura que recebe as compras (e que
 * vence em tal dia) ou o período do extrato. Fatura de destino já paga pede ainda o "importar mesmo assim".
 */
class ImportDestinationConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private ProfileMember $membro;

    private ExpenseCategory $categoria;

    private ExpenseSubcategory $subcategoria;

    protected function setUp(): void
    {
        parent::setUp();

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id, 'role' => MemberRole::Primary]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $this->membro);

        $this->categoria = ExpenseCategory::factory()->create(['necessity' => null]);
        $this->subcategoria = ExpenseSubcategory::factory()->create(['category_id' => $this->categoria->id]);
    }

    private function cartao(): CreditCard
    {
        return CreditCard::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')
            ->create(['card_name' => 'American Express', 'bank_name' => 'American Express', 'last_four_digits' => null, 'closing_day' => 25, 'due_day' => 10]);
    }

    private function conta(): BankAccount
    {
        return BankAccount::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')->create(['bank_name' => 'Itaú', 'current_balance' => '5000.00']);
    }

    private function documento(DocumentType $tipo, array $itens, array $sobre = []): DocumentUpload
    {
        return DocumentUpload::withoutProfileScope()->create($sobre + [
            'profile_id' => $this->perfil->id,
            'uploaded_by_user_id' => $this->membro->user_id,
            'member_id' => $this->membro->id,
            'document_type' => $tipo,
            'original_filename' => 'arquivo.pdf',
            'storage_path' => 'documentos/x.pdf',
            'processing_status' => ProcessingStatus::Completed,
            'extraction_summary' => ['itens' => $itens],
        ]);
    }

    private function categorizar($tela, int $i)
    {
        return $tela->set("necessidadePorItem.$i", 'essential')->set("categoriaPorItem.$i", $this->categoria->id)->set("subcategoriaPorItem.$i", $this->subcategoria->id);
    }

    private function faturaCartao(CreditCard $cartao, array $sobre = []): CreditCardInvoice
    {
        return CreditCardInvoice::create($sobre + [
            'profile_id' => $this->perfil->id,
            'credit_card_id' => $cartao->id,
            'year' => 2026, 'month' => 1,
            'closing_date' => '2026-01-25',
            'due_date' => '2026-02-10',
            'total_amount' => '625.44',
            'status' => InvoiceStatus::Open,
        ]);
    }

    // ---- fatura de cartão

    public function test_a_fatura_mostra_em_qual_fatura_as_compras_vao_cair(): void
    {
        $cartao = $this->cartao();
        $doc = $this->documento(DocumentType::CreditCardInvoice, [
            ['data' => '2026-01-10', 'descricao' => 'Padaria', 'valor' => '42.54', 'categoria_sugerida' => null],
            ['data' => '2026-01-12', 'descricao' => 'Farmácia', 'valor' => '100.00', 'categoria_sugerida' => null],
        ], ['credit_card_id' => $cartao->id]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id);
        $this->categorizar($this->categorizar($tela, 0), 1);

        $tela->assertSee('Confira antes de importar')
            ->assertSee('As 2 compras selecionadas serão lançadas na fatura que vence em 10/02/2026')
            ->assertSee('competência 01/2026')
            ->assertSee('ainda não existe e será criada')
            ->assertSee('Confere: é a fatura que vence em 10/02/2026');
    }

    public function test_sem_marcar_confere_a_fatura_nao_importa_nada(): void
    {
        $cartao = $this->cartao();
        $doc = $this->documento(DocumentType::CreditCardInvoice, [
            ['data' => '2026-01-10', 'descricao' => 'Padaria', 'valor' => '42.54', 'categoria_sugerida' => null],
        ], ['credit_card_id' => $cartao->id]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id);
        $this->categorizar($tela, 0)->call('confirmar')
            ->assertHasErrors('confirmar')
            ->assertSee('Confirme o destino da importação');

        self::assertSame(0, ExpenseRecord::withoutProfileScope()->count());

        $tela->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();
        self::assertSame(1, ExpenseRecord::withoutProfileScope()->count());
        // A próxima rodada confere de novo.
        $tela->assertSet('destinoConfere', false);
    }

    public function test_fatura_de_destino_ja_paga_bloqueia_ate_importar_mesmo_assim(): void
    {
        $cartao = $this->cartao();
        $paga = $this->faturaCartao($cartao, ['status' => InvoiceStatus::Paid, 'paid_at' => '2026-02-10', 'paid_amount' => '625.44']);
        $doc = $this->documento(DocumentType::CreditCardInvoice, [
            ['data' => '2026-01-10', 'descricao' => 'Padaria', 'valor' => '42.54', 'categoria_sugerida' => null],
        ], ['credit_card_id' => $cartao->id]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id);
        $this->categorizar($tela, 0)
            ->assertSee('já está paga')
            ->assertSee('Importar mesmo assim')
            ->set('destinoConfere', true)
            ->call('confirmar')
            ->assertHasErrors('confirmar')
            ->assertSee('Marque "Importar mesmo assim"');

        self::assertSame(0, ExpenseRecord::withoutProfileScope()->count());

        $tela->set('importarMesmoAssim', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame(1, ExpenseRecord::withoutProfileScope()->count());
        // O total é refeito pela soma dos lançamentos ligados à fatura (SUM no banco), não por um contador.
        self::assertSame('42.54', $paga->fresh()->total_amount);
    }

    public function test_fatura_ja_existente_mostra_o_total_de_hoje_sem_pedir_importar_mesmo_assim(): void
    {
        $cartao = $this->cartao();
        $this->faturaCartao($cartao);
        $doc = $this->documento(DocumentType::CreditCardInvoice, [
            ['data' => '2026-01-10', 'descricao' => 'Padaria', 'valor' => '42.54', 'categoria_sugerida' => null],
        ], ['credit_card_id' => $cartao->id]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id);
        $this->categorizar($tela, 0)
            ->assertSee('hoje com R$ 625,44')
            ->assertDontSee('Importar mesmo assim')
            ->set('destinoConfere', true)
            ->call('confirmar')
            ->assertHasNoErrors();
    }

    // ---- extrato

    public function test_o_extrato_mostra_o_periodo_e_a_pessoa_precisa_conferir(): void
    {
        $conta = $this->conta();
        $doc = $this->documento(DocumentType::BankStatement, [
            ['data' => '2026-01-02', 'descricao' => 'Mercado', 'valor' => '120.00', 'tipo' => 'despesa', 'categoria_sugerida' => null],
            ['data' => '2026-01-30', 'descricao' => 'Padaria', 'valor' => '30.00', 'tipo' => 'despesa', 'categoria_sugerida' => null],
            ['data' => '2026-02-02', 'descricao' => 'Farmácia', 'valor' => '50.00', 'tipo' => 'despesa', 'categoria_sugerida' => null],
        ], ['bank_account_id' => $conta->id]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id);
        $this->categorizar($this->categorizar($this->categorizar($tela, 0), 1), 2);

        $tela->assertSee('O extrato cobre 02/01/2026 a 02/02/2026')
            ->assertSee('jan/2026 (2), fev/2026 (1)')
            ->assertSee('Cada lançamento entra no mês da própria data')
            ->assertSee('Confere: é o extrato de 02/01/2026 a 02/02/2026')
            ->call('confirmar')
            ->assertHasErrors('confirmar');

        self::assertSame(0, ExpenseRecord::withoutProfileScope()->count());

        $tela->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();
        self::assertSame(3, ExpenseRecord::withoutProfileScope()->count());
    }

    public function test_o_pagamento_de_fatura_no_extrato_aparece_no_quadro_e_marca_a_fatura_como_paga(): void
    {
        $cartao = $this->cartao();
        $fatura = $this->faturaCartao($cartao, ['status' => InvoiceStatus::Closed]);
        $conta = $this->conta();
        $doc = $this->documento(DocumentType::BankStatement, [
            ['data' => '2026-02-10', 'descricao' => 'Pagamento fatura cartão American Express', 'valor' => '625.44', 'tipo' => 'despesa', 'categoria_sugerida' => null],
        ], ['bank_account_id' => $conta->id]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id);

        $tela->assertSee('marca como paga a fatura')
            ->assertSee('vence 10/02')
            ->call('confirmar')
            ->assertHasErrors('confirmar');

        self::assertSame(InvoiceStatus::Closed, $fatura->fresh()->status, 'sem conferir, nada é baixado');

        $tela->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $fatura->refresh();
        self::assertSame(InvoiceStatus::Paid, $fatura->status);
        self::assertSame('625.44', $fatura->paid_amount);
        self::assertSame('4374.56', $conta->fresh()->current_balance);
        self::assertSame(0, ExpenseRecord::withoutProfileScope()->count(), 'o pagamento da fatura não vira despesa');
    }

    public function test_pagamento_de_fatura_sem_fatura_cadastrada_diz_que_so_o_saldo_muda(): void
    {
        $conta = $this->conta();
        $doc = $this->documento(DocumentType::BankStatement, [
            ['data' => '2026-02-10', 'descricao' => 'Pagamento fatura cartão de crédito', 'valor' => '300.00', 'tipo' => 'despesa', 'categoria_sugerida' => null],
        ], ['bank_account_id' => $conta->id]);

        Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id)
            ->assertSee('1 pagamento de fatura sem fatura cadastrada: só o saldo da conta muda.');
    }

    public function test_o_quadro_nao_aparece_sem_linha_pronta(): void
    {
        $conta = $this->conta();
        $doc = $this->documento(DocumentType::BankStatement, [
            ['data' => '2026-01-02', 'descricao' => 'Mercado', 'valor' => '120.00', 'tipo' => 'despesa', 'categoria_sugerida' => null],
        ], ['bank_account_id' => $conta->id]);

        // A linha ainda está sem categoria: nada seria importado agora, então não há o que conferir.
        Livewire::test(DocumentsIndex::class)->call('revisar', $doc->id)->assertDontSee('Confira antes de importar');
    }
}
