<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\MemberRole;
use App\Enums\Necessity;
use App\Enums\ProcessingStatus;
use App\Livewire\Documents\DocumentsIndex;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\DocumentUpload;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\FinancialProfile;
use App\Models\InstallmentGroup;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\InstallmentService;
use App\Services\InvoiceService;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fatura de cartão com compra parcelada ("NETSHOES 03/10"): as parcelas que faltam já são dívida, então a importação as lança nas
 * próximas faturas (marcado por padrão, a pessoa confirma), e a fatura do mês seguinte atualiza a parcela já lançada em vez de duplicar.
 * O cartão fecha dia 20: compras de 5 de dezembro caem na fatura de dezembro/2026.
 */
class CreditCardInvoiceInstallmentProjectionTest extends TestCase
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

        $usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuario->id, 'role' => MemberRole::Primary]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $this->membro);

        $this->cartao = CreditCard::factory()->for($this->perfil, 'profile')->for($this->membro, 'member')->create(['closing_day' => 20, 'due_day' => 28]);
        $this->categoria = ExpenseCategory::factory()->create(['necessity' => null]);
        $this->subcategoria = ExpenseSubcategory::factory()->create(['category_id' => $this->categoria->id]);
    }

    /** @param  list<array<string, mixed>>  $itens */
    private function fatura(array $itens): DocumentUpload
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
            'extraction_summary' => ['itens' => $itens],
        ]);
    }

    /** @return array<string, mixed> */
    private function linha(string $data, string $descricao, string $valor, ?int $atual = null, ?int $total = null): array
    {
        return ['data' => $data, 'descricao' => $descricao, 'valor' => $valor, 'categoria_sugerida' => null, 'parcela_atual' => $atual, 'parcela_total' => $total];
    }

    /** Revisa e categoriza as linhas dadas (a categoria só é preenchida onde a revisão não trouxe uma). */
    private function revisar(DocumentUpload $documento, array $indices)
    {
        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $documento->id);

        foreach ($indices as $i) {
            if (($tela->get('categoriaPorItem')[$i] ?? '') === '') {
                $tela->set("necessidadePorItem.$i", 'essential')
                    ->set("categoriaPorItem.$i", $this->categoria->id)
                    ->set("subcategoriaPorItem.$i", $this->subcategoria->id);
            }
        }

        return $tela;
    }

    private function totalDaFatura(int $ano, int $mes): string
    {
        return CreditCardInvoice::query()->where('credit_card_id', $this->cartao->id)->where('year', $ano)->where('month', $mes)->firstOrFail()->total_amount;
    }

    public function test_compra_parcelada_projeta_as_parcelas_que_faltam_nas_proximas_faturas(): void
    {
        $documento = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $tela = $this->revisar($documento, [0, 1])
            ->assertSet('projetarPorItem.0', true)
            ->assertSet('projetarPorItem', [0 => true]);

        $tela->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $atual = ExpenseRecord::query()->where('source_document_id', $documento->id)->where('installment_number', 3)->sole();
        $projetadas = ExpenseRecord::query()->where('projected_from_document_id', $documento->id)->orderBy('installment_number')->get();

        self::assertCount(7, $projetadas);
        self::assertSame(range(4, 10), $projetadas->pluck('installment_number')->all());
        self::assertSame($atual->installment_group_id, $projetadas->first()->installment_group_id);

        $grupo = InstallmentGroup::query()->findOrFail($atual->installment_group_id);
        self::assertSame(10, $grupo->total_installments);
        self::assertSame('89.90', $grupo->installment_amount);
        self::assertSame('NETSHOES*TENIS', $grupo->description);

        // Uma parcela por fatura, de janeiro a julho de 2027, cada uma com data dentro do mês da própria fatura.
        $competencias = $projetadas->map(fn (ExpenseRecord $e) => $e->invoice->year.'-'.$e->invoice->month)->all();
        self::assertSame(['2027-1', '2027-2', '2027-3', '2027-4', '2027-5', '2027-6', '2027-7'], $competencias);
        self::assertSame('2027-01-05', $projetadas->first()->expense_date->toDateString());
        self::assertSame('NETSHOES*TENIS (4/10)', $projetadas->first()->description);

        foreach ($projetadas as $p) {
            self::assertSame('89.90', $p->amount);
            self::assertSame($this->categoria->id, $p->category_id);
            self::assertSame($this->subcategoria->id, $p->subcategory_id);
            self::assertSame(Necessity::Essential, $p->necessity);
            self::assertSame($this->cartao->id, $p->credit_card_id);
            self::assertNull($p->source_document_id);
        }

        self::assertSame('89.90', $this->totalDaFatura(2027, 1));
        self::assertSame('89.90', $this->totalDaFatura(2027, 7));
        self::assertSame('119.90', $this->totalDaFatura(2026, 12));
    }

    public function test_desmarcar_a_projecao_nao_cria_parcela_nenhuma(): void
    {
        $documento = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $this->revisar($documento, [0, 1])->set('projetarPorItem.0', false)->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame(2, ExpenseRecord::query()->where('source_document_id', $documento->id)->count());
        self::assertSame(0, ExpenseRecord::query()->whereNotNull('projected_from_document_id')->count());
        self::assertSame(0, InstallmentGroup::query()->count());
    }

    public function test_a_fatura_seguinte_atualiza_a_parcela_ja_lancada_em_vez_de_duplicar(): void
    {
        $primeira = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);
        $this->revisar($primeira, [0, 1])->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $prevista = ExpenseRecord::query()->where('projected_from_document_id', $primeira->id)->where('installment_number', 4)->sole();
        $antes = ExpenseRecord::query()->count();

        // A fatura de janeiro traz a parcela 4/10 com valor um pouco diferente (IOF).
        $segunda = $this->fatura([
            $this->linha('2026-10-05', 'NETSHOES*TENIS 04/10', '90.50', 4, 10),
            $this->linha('2027-01-10', 'Farmácia', '47.30'),
        ]);

        $tela = Livewire::test(DocumentsIndex::class)->call('revisar', $segunda->id)
            ->assertSet('parcelaPrevistaPorItem.0', $prevista->id)
            ->assertSet('usarPrevistaPorItem.0', true)
            // A compra já foi categorizada na primeira vez: a revisão a traz pronta.
            ->assertSet('categoriaPorItem.0', $this->categoria->id)
            ->assertSet('subcategoriaPorItem.0', $this->subcategoria->id)
            ->assertSet('necessidadePorItem.0', 'essential')
            ->assertNotSet('projetarPorItem.0', true);

        $tela->set('necessidadePorItem.1', 'essential')->set('categoriaPorItem.1', $this->categoria->id)->set('subcategoriaPorItem.1', $this->subcategoria->id)
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        // Só a Farmácia é lançamento novo: a parcela 4 é a mesma linha, atualizada.
        self::assertSame($antes + 1, ExpenseRecord::query()->count());

        $prevista->refresh();
        self::assertSame('90.50', $prevista->amount);
        self::assertSame($segunda->id, $prevista->source_document_id);
        self::assertNull($prevista->projected_from_document_id);
        self::assertSame('NETSHOES*TENIS 04/10', $prevista->description);
        self::assertSame('2027-1', $prevista->invoice->year.'-'.$prevista->invoice->month);

        // O total da fatura de janeiro é refeito: 90,50 da parcela + 47,30 da farmácia.
        self::assertSame('137.80', $this->totalDaFatura(2027, 1));
        // As parcelas 5 a 10 continuam esperando as faturas delas.
        self::assertSame(6, ExpenseRecord::query()->where('projected_from_document_id', $primeira->id)->count());
    }

    public function test_recusar_a_parcela_ja_lancada_cria_uma_nova_linha(): void
    {
        $primeira = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);
        $this->revisar($primeira, [0, 1])->set('destinoConfere', true)->call('confirmar');

        $segunda = $this->fatura([
            $this->linha('2027-01-05', 'OUTRA LOJA 04/10', '89.90', 4, 10),
            $this->linha('2027-01-10', 'Farmácia', '47.30'),
        ]);
        $antes = ExpenseRecord::query()->count();

        $this->revisar($segunda, [0, 1])->set('usarPrevistaPorItem.0', false)->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame($antes + 2, ExpenseRecord::query()->count());
        self::assertSame(7, ExpenseRecord::query()->where('projected_from_document_id', $primeira->id)->count(), 'a prevista continua intacta');
    }

    public function test_compra_parcelada_cadastrada_a_mao_nao_e_projetada_de_novo_e_e_atualizada_pela_fatura(): void
    {
        $grupo = app(InstallmentService::class)->create($this->cartao, [
            'description' => 'Tênis Netshoes', 'total_amount' => '899.00', 'installments' => 10,
            'purchase_date' => CarbonImmutable::parse('2026-10-05'), 'necessity' => Necessity::Essential,
            'category_id' => $this->categoria->id, 'subcategory_id' => $this->subcategoria->id,
        ], auth()->id());
        $manual = $grupo->installments()->where('installment_number', 3)->sole();

        // A parcela 3 de uma compra de 5 de outubro cai na fatura de dezembro; a fatura traz o nome do lojista.
        $fatura = $this->fatura([
            $this->linha('2026-10-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $this->revisar($fatura, [0, 1])
            ->assertSet('parcelaPrevistaPorItem.0', $manual->id)
            ->assertNotSet('projetarPorItem.0', true)
            ->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame($fatura->id, $manual->fresh()->source_document_id);
        self::assertSame(10, ExpenseRecord::query()->where('installment_group_id', $grupo->id)->count(), 'nenhuma parcela a mais');
        self::assertSame(1, InstallmentGroup::query()->count());
    }

    public function test_parcelas_seguintes_ja_lancadas_nao_sao_projetadas_de_novo(): void
    {
        app(InstallmentService::class)->create($this->cartao, [
            'description' => 'Tênis Netshoes', 'total_amount' => '899.00', 'installments' => 10,
            'purchase_date' => CarbonImmutable::parse('2026-10-05'), 'necessity' => Necessity::Essential,
            'category_id' => $this->categoria->id,
        ], auth()->id());
        // A parcela 2 já foi lida antes (tem linha de fatura): sobra a 3, que a pessoa vê agora, sem parcela solta para tomar.
        ExpenseRecord::query()->where('installment_number', 3)->update(['source_document_id' => $this->fatura([])->id]);

        $fatura = $this->fatura([
            $this->linha('2026-10-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $this->revisar($fatura, [0, 1])
            ->assertSet('parcelaPrevistaPorItem', [])
            ->assertSet('projetarPorItem', [])
            ->assertSee('As parcelas seguintes desta compra já estão lançadas');
    }

    public function test_parcela_de_compra_antiga_cai_na_fatura_do_documento_e_projeta_a_partir_dela(): void
    {
        // A data da parcela 7/12 é a da compra original (junho): pela data ela cairia numa fatura que já passou.
        $documento = $this->fatura([
            $this->linha('2026-06-10', 'MAGALU*NOTEBOOK 07/12', '215.33', 7, 12),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
            $this->linha('2026-12-12', 'Mercado', '120.00'),
        ]);

        $this->revisar($documento, [0, 1, 2])->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $atual = ExpenseRecord::query()->where('source_document_id', $documento->id)->where('installment_number', 7)->sole();
        self::assertSame('2026-12', $atual->invoice->year.'-'.sprintf('%02d', $atual->invoice->month));

        $projetadas = ExpenseRecord::query()->where('projected_from_document_id', $documento->id)->orderBy('installment_number')->get();
        self::assertSame(range(8, 12), $projetadas->pluck('installment_number')->all());
        self::assertSame('2027-1', $projetadas->first()->invoice->year.'-'.$projetadas->first()->invoice->month);
        self::assertSame('2027-5', $projetadas->last()->invoice->year.'-'.$projetadas->last()->invoice->month);
    }

    public function test_estorno_e_parcela_sem_total_nao_projetam(): void
    {
        $documento = $this->fatura([
            $this->linha('2026-12-05', 'Loja Centro 04', '120.00', 4, null),
            $this->linha('2026-12-06', 'Compra parcelada contestada 02/05', '-80.00', 2, 5),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $tela = $this->revisar($documento, [0, 1, 2])->assertSet('projetarPorItem', []);
        $tela->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertSame(3, ExpenseRecord::query()->count());
        self::assertSame(0, InstallmentGroup::query()->count());
    }

    public function test_fatura_ja_fechada_nao_recebe_parcela_projetada(): void
    {
        // Fatura de janeiro já fechada (ex.: importando uma fatura antiga): aquele mês já foi cobrado.
        $janeiro = app(InvoiceService::class)->ensureInvoice($this->cartao, 2027, 1);
        $janeiro->update(['status' => InvoiceStatus::Closed]);

        $documento = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 08/10', '89.90', 8, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $this->revisar($documento, [0, 1])->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $projetadas = ExpenseRecord::query()->where('projected_from_document_id', $documento->id)->orderBy('installment_number')->get();
        self::assertSame([10], $projetadas->pluck('installment_number')->all());
        self::assertSame('2027-2', $projetadas->first()->invoice->year.'-'.$projetadas->first()->invoice->month);
    }

    public function test_confirmar_duas_vezes_nao_projeta_em_dobro(): void
    {
        $documento = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $tela = $this->revisar($documento, [0, 1]);
        $tela->set('destinoConfere', true)->call('confirmar');
        $tela->set('destinoConfere', true)->call('confirmar');

        self::assertSame(7, ExpenseRecord::query()->whereNotNull('projected_from_document_id')->count());
        self::assertSame(1, InstallmentGroup::query()->count());
    }

    public function test_a_projecao_herda_a_privacidade_do_cartao(): void
    {
        $this->cartao->update(['visible_to_partner' => false]);

        $documento = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $this->revisar($documento, [0, 1])->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        $projetadas = ExpenseRecord::query()->where('projected_from_document_id', $documento->id)->get();
        self::assertCount(7, $projetadas);
        self::assertTrue($projetadas->every(fn (ExpenseRecord $e) => $e->is_private), 'cartão oculto do cônjuge: as parcelas nascem ocultas');
    }

    public function test_parcela_de_outro_perfil_nunca_e_tomada(): void
    {
        $outro = FinancialProfile::factory()->create();
        $cartaoDeOutro = CreditCard::factory()->for($outro, 'profile')->create();
        $categoriaOutro = ExpenseCategory::factory()->create(['necessity' => null]);
        $grupoOutro = InstallmentGroup::withoutProfileScope()->create([
            'profile_id' => $outro->id, 'description' => 'NETSHOES TENIS', 'total_amount' => '899.00', 'total_installments' => 10,
            'installment_amount' => '89.90', 'first_installment_date' => '2026-10-05', 'credit_card_id' => $cartaoDeOutro->id,
        ]);
        $alheia = ExpenseRecord::withoutProfileScope()->create([
            'profile_id' => $outro->id, 'description' => 'NETSHOES TENIS (4/10)', 'necessity' => Necessity::Essential, 'category_id' => $categoriaOutro->id,
            'amount' => '89.90', 'expense_date' => '2027-01-05', 'credit_card_id' => $cartaoDeOutro->id, 'installment_group_id' => $grupoOutro->id, 'installment_number' => 4,
        ]);

        $documento = $this->fatura([
            $this->linha('2027-01-05', 'NETSHOES*TENIS 04/10', '89.90', 4, 10),
            $this->linha('2027-01-10', 'Farmácia', '47.30'),
        ]);

        $tela = $this->revisar($documento, [0, 1])->assertNotSet('usarPrevistaPorItem.0', true);
        // Mesmo forçando o id de outro perfil, o servidor não toma o lançamento.
        $tela->set('parcelaPrevistaPorItem.0', $alheia->id)->set('usarPrevistaPorItem.0', true)->set('destinoConfere', true)->call('confirmar')->assertHasNoErrors();

        self::assertNull(ExpenseRecord::withoutProfileScope()->find($alheia->id)->source_document_id);
        self::assertSame('89.90', ExpenseRecord::withoutProfileScope()->find($alheia->id)->amount);
        self::assertSame(1, ExpenseRecord::query()->where('source_document_id', $documento->id)->where('installment_number', 4)->count());
    }

    public function test_o_aviso_ao_importar_conta_as_parcelas_que_serao_criadas(): void
    {
        $documento = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-06', 'Amazon fone 02/03', '64.00', 2, 3),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);

        $tela = $this->revisar($documento, [0, 1, 2]);
        // 7 parcelas de 89,90 (jan a jul/27) + 1 de 64,00 (jan/27) = 693,30.
        $tela->assertSee('Também serão criadas 8 parcelas nas próximas faturas (jan/27 a jul/27), somando R$ 693,30');

        $tela->set('projetarPorItem.1', false)->assertSee('Também serão criadas 7 parcelas nas próximas faturas (jan/27 a jul/27), somando R$ 629,30');
        $tela->set('projetarPorItem.0', false)->assertDontSee('Também serão criadas');
    }

    public function test_o_aviso_diz_que_a_parcela_ja_lancada_sera_atualizada(): void
    {
        $primeira = $this->fatura([
            $this->linha('2026-12-05', 'NETSHOES*TENIS 03/10', '89.90', 3, 10),
            $this->linha('2026-12-08', 'Padaria', '30.00'),
        ]);
        $this->revisar($primeira, [0, 1])->set('destinoConfere', true)->call('confirmar');

        $segunda = $this->fatura([
            $this->linha('2027-01-05', 'NETSHOES*TENIS 04/10', '89.90', 4, 10),
            $this->linha('2027-01-10', 'Farmácia', '47.30'),
        ]);

        Livewire::test(DocumentsIndex::class)->call('revisar', $segunda->id)
            ->assertSee('1 parcela já lançada atualizada')
            ->assertSee('para a compra não ser contada duas vezes');
    }
}
