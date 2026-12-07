<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\MemberRole;
use App\Enums\ProcessingStatus;
use App\Livewire\Documents\DocumentsIndex;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\DocumentUpload;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\FinancialProfile;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\Extraction\DocumentSchemas;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Um arquivo de fatura é UMA fatura: tudo o que está nele entra nela, mesmo com data antiga (parcela, encargo ou IOF de um
 * parcelamento trazem a data em que ele foi feito), e o gasto conta no mês em que é cobrado.
 * O cartão fecha dia 25 e vence dia 10: a fatura que vence em 10/12/2026 é a de competência 11/2026.
 */
class InvoiceImportSingleInvoiceTest extends TestCase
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

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id, 'role' => MemberRole::Primary]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $this->membro);

        $this->cartao = CreditCard::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')->create(['closing_day' => 25, 'due_day' => 10]);
        $this->categoria = ExpenseCategory::factory()->create(['necessity' => null]);
        $this->subcategoria = ExpenseSubcategory::factory()->create(['category_id' => $this->categoria->id]);
    }

    /** @param  list<array<string, mixed>>  $itens */
    private function fatura(array $itens, array $leitura = []): DocumentUpload
    {
        return DocumentUpload::withoutProfileScope()->create([
            'profile_id' => $this->perfil->id,
            'uploaded_by_user_id' => $this->membro->user_id,
            'member_id' => $this->membro->id,
            'credit_card_id' => $this->cartao->id,
            'document_type' => DocumentType::CreditCardInvoice,
            'original_filename' => 'fatura.pdf',
            'storage_path' => 'documentos/x.pdf',
            'processing_status' => ProcessingStatus::Completed,
            'extraction_summary' => ['itens' => $itens] + $leitura,
        ]);
    }

    /** @return array<string, mixed> */
    private function linha(string $data, string $descricao, string $valor, ?int $atual = null, ?int $total = null): array
    {
        return ['data' => $data, 'descricao' => $descricao, 'valor' => $valor, 'categoria_sugerida' => null, 'parcela_atual' => $atual, 'parcela_total' => $total];
    }

    /** @return list<array<string, mixed>> o caso que motivou a regra */
    private function linhasComParcelamentoAntigo(): array
    {
        return [
            $this->linha('2026-11-05', 'Padaria', '42.00'),
            $this->linha('2026-11-20', 'Mercado', '100.00'),
            $this->linha('2026-01-15', 'ENCARGOS SOBRE PARCELADO', '92.07'),
            $this->linha('2026-01-15', 'IOF DIARIO SOBRE PARCELADO', '17.66'),
            $this->linha('2026-01-15', 'PARC.FATURA 11/12', '625.44', 11, 12),
        ];
    }

    private function categorizar($tela, array $indices)
    {
        foreach ($indices as $i) {
            $tela->set("necessidadePorItem.$i", 'essential')->set("categoriaPorItem.$i", $this->categoria->id)->set("subcategoriaPorItem.$i", $this->subcategoria->id);
        }

        return $tela;
    }

    private function competencia(ExpenseRecord $despesa): string
    {
        return sprintf('%04d-%02d', $despesa->invoice->year, $despesa->invoice->month);
    }

    private function despesa(string $descricao): ExpenseRecord
    {
        return ExpenseRecord::query()->where('description', $descricao)->sole();
    }

    public function test_encargo_iof_e_parcela_com_data_antiga_entram_na_fatura_do_arquivo(): void
    {
        $documento = $this->fatura($this->linhasComParcelamentoAntigo());

        $tela = $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [0, 1, 2, 3, 4]);

        $tela->assertSet('faturaDoDocumento', '2026-11')
            ->assertSee('As 5 compras selecionadas serão lançadas na fatura que vence em 10/12/2026')
            ->assertSee('3 lançamentos têm data fora do período desta fatura')
            ->assertSee('contam no fluxo de caixa de 11/2026')
            ->assertSee('Lançar a parcela que falta na próxima fatura')
            ->assertDontSee('vence em 10/02/2026,')
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame(['2026-11', '2026-12'], CreditCardInvoice::query()->where('credit_card_id', $this->cartao->id)
            ->orderBy('year')->orderBy('month')->get()->map(fn ($f) => sprintf('%04d-%02d', $f->year, $f->month))->all());

        $novembro = CreditCardInvoice::query()->where('credit_card_id', $this->cartao->id)->where('month', 11)->sole();
        self::assertSame('877.17', $novembro->total_amount);

        $encargo = $this->despesa('ENCARGOS SOBRE PARCELADO');
        self::assertSame('2026-11', $this->competencia($encargo));
        self::assertSame('2026-11-15', $encargo->expense_date->toDateString());
        self::assertSame(11, $encargo->month, 'o gasto conta no fluxo de caixa de novembro');
        self::assertSame('Data na fatura: 15/01/2026.', $encargo->notes);

        // Quem está dentro do ciclo fica com a própria data, sem observação.
        $padaria = $this->despesa('Padaria');
        self::assertSame('2026-11-05', $padaria->expense_date->toDateString());
        self::assertNull($padaria->notes);

        $ultima = ExpenseRecord::query()->where('projected_from_document_id', $documento->id)->sole();
        self::assertSame(12, $ultima->installment_number);
        self::assertSame('2026-12', $this->competencia($ultima));

        self::assertSame(2026, $documento->fresh()->reference_year);
        self::assertSame(11, $documento->fresh()->reference_month);
    }

    public function test_o_vencimento_lido_no_documento_vale_mais_que_as_datas_das_linhas(): void
    {
        // Só linhas antigas: pelas datas não haveria como saber. O vencimento impresso (10/10) cai no sábado: o banco empurra para o dia 12.
        $documento = $this->fatura([$this->linha('2026-01-15', 'ENCARGOS SOBRE PARCELADO', '92.07')], ['vencimento_fatura' => '2026-10-12']);

        $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [0])
            ->assertSet('faturaDoDocumento', '2026-09')
            ->assertSee('vence em 10/10/2026')
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $encargo = $this->despesa('ENCARGOS SOBRE PARCELADO');
        self::assertSame('2026-09', $this->competencia($encargo));
        self::assertSame('2026-09-15', $encargo->expense_date->toDateString());
    }

    public function test_a_pessoa_pode_trocar_a_fatura_e_confere_de_novo(): void
    {
        $documento = $this->fatura($this->linhasComParcelamentoAntigo());

        $tela = $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [0, 1, 2, 3, 4]);

        $tela->set('projetarPorItem.4', false)
            ->set('destinoConfere', true)
            ->set('faturaDoDocumento', '2026-12')
            ->assertSet('destinoConfere', false)
            ->assertSet('projetarPorItem.4', false)
            ->assertSee('Confere: é a fatura que vence em 10/01/2027')
            ->call('confirmar')->assertHasErrors('confirmar')
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame(1, CreditCardInvoice::query()->count());
        self::assertSame('2026-12', $this->competencia($this->despesa('Mercado')));
        self::assertSame('2026-12', $this->competencia($this->despesa('PARC.FATURA 11/12')));
    }

    public function test_a_rodada_seguinte_continua_na_mesma_fatura(): void
    {
        $documento = $this->fatura($this->linhasComParcelamentoAntigo());

        // Primeira rodada: só duas linhas prontas, na fatura que a pessoa escolheu.
        $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [0, 1])
            ->set('faturaDoDocumento', '2026-12')->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [2, 3])
            ->assertSet('faturaDoDocumento', '2026-12')
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame('2026-12', $this->competencia($this->despesa('IOF DIARIO SOBRE PARCELADO')));
    }

    public function test_compra_logo_depois_do_fechamento_cadastrado_fica_na_fatura_com_a_propria_data(): void
    {
        // O banco fechou dois dias depois do que está no cartão: a compra do dia 27 está no arquivo, então é desta fatura.
        $documento = $this->fatura([
            $this->linha('2026-11-05', 'Padaria', '42.00'),
            $this->linha('2026-11-10', 'Farmácia', '10.00'),
            $this->linha('2026-11-27', 'Cinema', '60.00'),
        ]);

        $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [0, 1, 2])
            ->assertSet('faturaDoDocumento', '2026-11')
            ->assertDontSee('data fora do período')
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $cinema = $this->despesa('Cinema');
        self::assertSame('2026-11', $this->competencia($cinema));
        self::assertSame('2026-11-27', $cinema->expense_date->toDateString());
    }

    public function test_fatura_fora_da_lista_nao_e_aceita(): void
    {
        $documento = $this->fatura($this->linhasComParcelamentoAntigo());

        $this->categorizar(Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id), [0])
            ->set('faturaDoDocumento', '2019-03')->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame('2026-11', $this->competencia($this->despesa('Padaria')));
    }

    public function test_a_leitura_pede_o_vencimento_da_fatura(): void
    {
        $esquema = DocumentSchemas::for(DocumentType::CreditCardInvoice);

        self::assertArrayHasKey('vencimento_fatura', $esquema['properties']);
        self::assertContains('vencimento_fatura', $esquema['required']);
        self::assertStringContainsString('vencimento_fatura', DocumentSchemas::promptFor(DocumentType::CreditCardInvoice));
        self::assertArrayNotHasKey('vencimento_fatura', DocumentSchemas::for(DocumentType::BankStatement)['properties']);
    }
}
