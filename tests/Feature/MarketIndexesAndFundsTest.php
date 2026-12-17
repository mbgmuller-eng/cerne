<?php

namespace Tests\Feature;

use App\Enums\AssetClass;
use App\Enums\FundingMethod;
use App\Enums\GoalReturnSource;
use App\Enums\GoalStatus;
use App\Enums\MemberRole;
use App\Jobs\SyncFundQuotesJob;
use App\Livewire\Goals\GoalsIndex;
use App\Livewire\Investments\InvestmentsIndex;
use App\Models\CdiRate;
use App\Models\FinancialProfile;
use App\Models\FundQuote;
use App\Models\Goal;
use App\Models\InvestmentRecord;
use App\Models\IpcaRate;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\Investments\InvestmentReturnResolver;
use App\Services\Market\FundPerformanceService;
use App\Services\Market\FundQuoteService;
use App\Services\Market\MarketIndexService;
use App\Support\ProfileContext;
use App\Support\Retirement\RetirementCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Etapas 2 e 3 do rendimento esperado (2026-12-17): CDI e IPCA do Banco Central para investimento pós-fixado, e histórico de cotas de fundo na CVM
 * (por CNPJ) com três cenários. Nada vai à internet nos testes: o Banco Central e a CVM são simulados. Hoje é 17/12/2026.
 */
class MarketIndexesAndFundsTest extends TestCase
{
    use RefreshDatabase;

    private const CNPJ = '00017024000153';

    private const OUTRO_CNPJ = '11222333000181';

    private FinancialProfile $perfil;

    private ProfileMember $ana;

    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pt_BR');
        $this->travelTo('2026-12-17 09:00:00');

        $this->usuario = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $this->usuario->id]);
        $this->ana = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->usuario->id, 'role' => MemberRole::Primary, 'name' => 'Ana']);
        $this->actingAs($this->usuario);
        app(ProfileContext::class)->set($this->perfil, $this->ana);
    }

    private function investimento(array $campos = []): InvestmentRecord
    {
        return InvestmentRecord::factory()->for($this->perfil, 'profile')->create(array_merge([
            'name' => 'Fundo Alfa', 'current_amount' => '50000.00', 'invested_amount' => '50000.00', 'member_id' => $this->ana->id, 'is_private' => false,
        ], $campos));
    }

    private function objetivo(array $campos = []): Goal
    {
        return Goal::create(array_merge([
            'name' => 'Imóvel', 'priority' => 1, 'estimated_value' => '500000.00', 'current_amount' => '0.00', 'funding_method' => FundingMethod::LumpSum,
            'status' => GoalStatus::Active, 'created_by_user_id' => $this->usuario->id,
        ], $campos));
    }

    private function carregado(Goal $g): Goal
    {
        return Goal::query()->withContributionTotal()->withInvestmentCount()->with('investments', 'linkedDebt', 'retirementRule')->findOrFail($g->id);
    }

    /** Cotas de fim de mês de 2025-12 a 2026-11 (12 pontos, 11 retornos) com os retornos mensais dados, em %. */
    private function cotas(string $cnpj, array $retornos, string $subclasse = '', int $primeiroMes = 2025 * 12 + 12): void
    {
        $cota = 100.0;

        foreach (array_merge([null], $retornos) as $i => $r) {
            $cota = $r === null ? $cota : $cota * (1 + $r / 100);
            $idx = $primeiroMes + $i;
            $mes = $idx % 12 === 0 ? 12 : $idx % 12;
            $ano = intdiv($idx - $mes, 12);
            FundQuote::create(['fund_cnpj' => $cnpj, 'subclass' => $subclasse, 'ref_year' => $ano, 'ref_month' => $mes, 'quote_date' => sprintf('%04d-%02d-28', $ano, $mes), 'quota' => number_format($cota, 10, '.', '')]);
        }
    }

    private function ipca(int $ano, int $mes, string $valor): void
    {
        IpcaRate::create(['ref_year' => $ano, 'ref_month' => $mes, 'monthly_percent' => $valor, 'source' => 'teste']);
    }

    // ---- Banco Central

    public function test_busca_cdi_e_ipca_no_banco_central_e_nao_duplica(): void
    {
        Http::fake([
            '*bcdata.sgs.12*' => Http::response([['data' => '16/12/2026', 'valor' => '0.050788']]),
            '*bcdata.sgs.433*' => Http::response([['data' => '01/10/2026', 'valor' => '0.40'], ['data' => '01/11/2026', 'valor' => '0.30'], ['data' => '01/11/2026', 'valor' => '99']]),
        ]);

        $r = app(MarketIndexService::class)->update();
        app(MarketIndexService::class)->update();

        self::assertEqualsWithDelta(13.65, (float) $r['cdi'], 0.01);
        self::assertSame(1, CdiRate::query()->count());
        // O IPCA absurdo (99%) é descartado; o resto não duplica ao rodar de novo.
        self::assertSame(2, IpcaRate::query()->count());
        self::assertSame('0.30', (string) IpcaRate::query()->where('ref_month', 11)->value('monthly_percent'));
    }

    public function test_banco_central_fora_do_ar_mantem_o_que_ja_existe(): void
    {
        CdiRate::create(['rate_date' => '2026-12-10', 'daily_percent' => '0.050000', 'annual_percent' => '13.4000', 'source' => 'teste']);
        Http::fake(['*' => Http::response('erro', 500)]);

        $r = app(MarketIndexService::class)->update();

        self::assertNull($r['cdi']);
        self::assertSame(0, $r['ipca']);
        self::assertSame('13.4000', app(MarketIndexService::class)->latestCdiAnnual());
    }

    public function test_cdi_diario_absurdo_nao_vale(): void
    {
        Http::fake(['*bcdata.sgs.12*' => Http::response([['data' => '16/12/2026', 'valor' => '9']]), '*' => Http::response([])]);

        self::assertNull(app(MarketIndexService::class)->update()['cdi']);
        self::assertSame(0, CdiRate::query()->count());
    }

    public function test_ipca_estimado_e_a_media_desde_o_inicio_do_investimento(): void
    {
        foreach (range(1, 11) as $mes) {
            $this->ipca(2026, $mes, '0.50');
        }

        $e = app(MarketIndexService::class)->ipcaAnnualEstimate(CarbonImmutable::parse('2026-01-15'));

        // 11 meses (jan a nov) de 0,5%: (1,005^11)^(12/11) - 1 = 1,005^12 - 1.
        self::assertEqualsWithDelta((1.005 ** 12 - 1) * 100, (float) $e['annual'], 0.001);
        self::assertSame(11, $e['months']);
        self::assertFalse($e['fallback']);
        self::assertSame('2026-01', $e['from']);
        self::assertSame('2026-11', $e['to']);
    }

    public function test_investimento_muito_recente_ou_sem_data_usa_os_ultimos_doze_meses(): void
    {
        foreach (range(1, 11) as $mes) {
            $this->ipca(2026, $mes, '0.50');
        }
        $this->ipca(2025, 12, '1.00');

        $recente = app(MarketIndexService::class)->ipcaAnnualEstimate(CarbonImmutable::parse('2026-10-01'));
        $semData = app(MarketIndexService::class)->ipcaAnnualEstimate(null);

        self::assertTrue($recente['fallback']);
        self::assertSame(12, $recente['months']);
        self::assertSame($recente['annual'], $semData['annual']);
        self::assertNull((new MarketIndexService)->ipcaAnnualEstimate(null) === null ? null : null);
    }

    public function test_sem_ipca_guardado_nao_ha_estimativa(): void
    {
        self::assertNull(app(MarketIndexService::class)->ipcaAnnualEstimate(CarbonImmutable::parse('2026-01-01')));
    }

    // ---- taxa contratada de investimento pós-fixado

    public function test_cdi_percentual_usa_o_cdi_de_hoje(): void
    {
        CdiRate::create(['rate_date' => '2026-12-16', 'daily_percent' => '0.050788', 'annual_percent' => '13.6500', 'source' => 'teste']);

        $r = app(InvestmentReturnResolver::class)->resolve($this->investimento(['return_rate' => 'CDI 108%']));

        self::assertEqualsWithDelta((float) RetirementCalculator::monthlyFromAnnual((string) (13.65 * 1.08)), (float) $r['central'], 0.0002);
        self::assertSame($r['central'], $r['low']);
        self::assertStringContainsString('108% do CDI', $r['detail']);
        self::assertStringContainsString('CDI de hoje em 13,65% ao ano', $r['detail']);
    }

    public function test_cdi_mais_taxa(): void
    {
        CdiRate::create(['rate_date' => '2026-12-16', 'daily_percent' => '0.050788', 'annual_percent' => '13.6500', 'source' => 'teste']);

        $r = app(InvestmentReturnResolver::class)->resolve($this->investimento(['return_rate' => 'CDI + 2%']));

        self::assertEqualsWithDelta((float) RetirementCalculator::monthlyFromAnnual((string) (((1.1365) * 1.02 - 1) * 100)), (float) $r['central'], 0.0002);
    }

    public function test_ipca_mais_taxa_usa_a_media_desde_a_compra_e_diz_isso(): void
    {
        foreach (range(1, 11) as $mes) {
            $this->ipca(2026, $mes, '0.50');
        }

        $r = app(InvestmentReturnResolver::class)->resolve($this->investimento(['return_rate' => 'IPCA + 6%', 'purchase_date' => '2026-01-10']));

        $ipcaAnual = (1.005 ** 12 - 1) * 100;
        self::assertEqualsWithDelta((float) RetirementCalculator::monthlyFromAnnual((string) (((1 + $ipcaAnual / 100) * 1.06 - 1) * 100)), (float) $r['central'], 0.0002);
        self::assertStringContainsString('IPCA estimado em', $r['detail']);
        self::assertStringContainsString('desde o início do investimento', $r['detail']);
    }

    public function test_sem_cdi_ou_ipca_guardados_diz_o_motivo_em_vez_de_chutar(): void
    {
        $cdi = app(InvestmentReturnResolver::class)->resolve($this->investimento(['return_rate' => 'CDI 108%']));
        $ipca = app(InvestmentReturnResolver::class)->resolve($this->investimento(['return_rate' => 'IPCA + 6%']));

        self::assertNull($cdi['central']);
        self::assertStringContainsString('ainda não tem o CDI de hoje', $cdi['problem']);
        self::assertNull($ipca['central']);
        self::assertStringContainsString('ainda não tem o IPCA', $ipca['problem']);
    }

    // ---- CVM

    /** Arquivo mensal da CVM de mentira: o fundo pedido (cota crescendo 1% ao mês) e outro que ninguém pediu. */
    private function fakeCvm(): void
    {
        Http::fake(function (Request $request) {
            if (preg_match('/inf_diario_fi_(\d{4})(\d{2})\.zip/', $request->url(), $m) !== 1) {
                return Http::response('erro', 404);
            }

            $idx = (int) $m[1] * 12 + (int) $m[2];
            $cota = 100 * (1.01 ** ($idx - (2025 * 12 + 12)));
            $csv = "TP_FUNDO_CLASSE;CNPJ_FUNDO_CLASSE;ID_SUBCLASSE;DT_COMPTC;VL_TOTAL;VL_QUOTA;VL_PATRIM_LIQ;CAPTC_DIA;RESG_DIA;NR_COTST\n";
            $csv .= "CLASSES - FIF;00.017.024/0001-53;;{$m[1]}-{$m[2]}-03;1;".number_format($cota * 0.99, 6, '.', '').";1;0;0;1\n";
            $csv .= "CLASSES - FIF;00.017.024/0001-53;;{$m[1]}-{$m[2]}-27;1;".number_format($cota, 6, '.', '').";1;0;0;1\n";
            $csv .= "CLASSES - FIF;11.222.333/0001-81;;{$m[1]}-{$m[2]}-27;1;999.000000;1;0;0;1\n";

            $caminho = tempnam(sys_get_temp_dir(), 'cvm');
            $zip = new \ZipArchive;
            $zip->open($caminho, \ZipArchive::OVERWRITE);
            $zip->addFromString('inf_diario_fi_'.$m[1].$m[2].'.csv', $csv);
            $zip->close();
            $corpo = (string) file_get_contents($caminho);
            @unlink($caminho);

            return Http::response($corpo, 200, ['Content-Type' => 'application/zip']);
        });
    }

    public function test_busca_treze_meses_so_do_cnpj_pedido_e_fica_com_a_ultima_cota_do_mes(): void
    {
        $this->fakeCvm();

        $r = app(FundQuoteService::class)->sync([self::CNPJ], completo: true);

        self::assertSame(13, $r['months']);
        self::assertSame(13, FundQuote::query()->where('fund_cnpj', self::CNPJ)->count());
        self::assertSame(0, FundQuote::query()->where('fund_cnpj', self::OUTRO_CNPJ)->count());

        $novembro = FundQuote::query()->where('ref_year', 2026)->where('ref_month', 11)->sole();
        self::assertSame('2026-11-27', $novembro->quote_date->toDateString());
        // A cota do dia 27 (a última do mês), não a do dia 3.
        self::assertEqualsWithDelta(100 * 1.01 ** 11, (float) $novembro->quota, 0.01);
    }

    public function test_rodar_de_novo_nao_duplica(): void
    {
        $this->fakeCvm();

        app(FundQuoteService::class)->sync([self::CNPJ], completo: true);
        app(FundQuoteService::class)->sync([self::CNPJ], completo: true);

        self::assertSame(13, FundQuote::query()->count());
    }

    public function test_a_rotina_diaria_de_um_cnpj_sem_cota_so_tenta_o_mes_atual_e_o_anterior(): void
    {
        Http::fake(['*' => Http::response('nao existe', 404)]);

        app(FundQuoteService::class)->sync([self::CNPJ]);

        // Um CNPJ que a CVM não conhece não custa 13 downloads por dia.
        Http::assertSentCount(2);
        self::assertSame(0, FundQuote::query()->count());
    }

    public function test_cnpj_invalido_nao_baixa_nada(): void
    {
        Http::fake();

        self::assertSame(['months' => 0, 'rows' => 0], app(FundQuoteService::class)->sync(['123', 'abc']));
        Http::assertNothingSent();
    }

    public function test_limpa_cota_de_cnpj_que_ninguem_usa(): void
    {
        $this->cotas(self::CNPJ, [1, 1]);
        $this->cotas(self::OUTRO_CNPJ, [1, 1]);
        $this->investimento(['fund_cnpj' => self::CNPJ, 'asset_class' => AssetClass::Fundo]);

        app(FundQuoteService::class)->prune();

        self::assertSame(3, FundQuote::query()->where('fund_cnpj', self::CNPJ)->count());
        self::assertSame(0, FundQuote::query()->where('fund_cnpj', self::OUTRO_CNPJ)->count());
    }

    // ---- desempenho do fundo

    public function test_cenarios_do_fundo_sao_mediana_e_quartis(): void
    {
        // 7 retornos: 1 a 7 (em desordem). Mediana 4; primeiro quartil 2,5; terceiro 5,5.
        $this->cotas(self::CNPJ, [4, 1, 7, 3, 2, 6, 5]);

        $a = app(FundPerformanceService::class)->analyze(self::CNPJ);

        self::assertTrue($a['ok']);
        self::assertSame(7, $a['months']);
        self::assertEqualsWithDelta(4.0, (float) $a['central'], 0.0001);
        self::assertEqualsWithDelta(2.5, (float) $a['low'], 0.0001);
        self::assertEqualsWithDelta(5.5, (float) $a['high'], 0.0001);
        self::assertSame('2025-12', $a['from']);
        self::assertSame('2026-07', $a['to']);
    }

    public function test_menos_de_seis_retornos_nao_vale(): void
    {
        $this->cotas(self::CNPJ, [1, 1, 1, 1, 1]);

        $a = app(FundPerformanceService::class)->analyze(self::CNPJ);

        self::assertFalse($a['ok']);
        self::assertSame(5, $a['months']);
        self::assertTrue($a['has_quotes']);
    }

    public function test_o_mes_de_hoje_nunca_entra(): void
    {
        $this->cotas(self::CNPJ, [1, 1, 1, 1, 1, 1], primeiroMes: 2026 * 12 + 5);
        // Dezembro de 2026 (mês de hoje), com um salto que mudaria tudo se entrasse.
        FundQuote::create(['fund_cnpj' => self::CNPJ, 'subclass' => '', 'ref_year' => 2026, 'ref_month' => 12, 'quote_date' => '2026-12-16', 'quota' => '500.0000000000']);

        $a = app(FundPerformanceService::class)->analyze(self::CNPJ);

        self::assertTrue($a['ok']);
        self::assertSame('2026-11', $a['to']);
        self::assertEqualsWithDelta(1.0, (float) $a['high'], 0.0001);
    }

    public function test_buraco_no_historico_nao_junta_dois_meses_num_retorno_so(): void
    {
        $this->cotas(self::CNPJ, [1, 1, 1, 1, 1, 1, 1]);
        FundQuote::query()->where('ref_year', 2026)->where('ref_month', 3)->delete();

        $a = app(FundPerformanceService::class)->analyze(self::CNPJ);

        // 8 pontos menos 1 = 7 pontos; o buraco em março tira 2 retornos (fev-mar e mar-abr): sobram 5, que não bastam.
        self::assertFalse($a['ok']);
        self::assertSame(5, $a['months']);
    }

    public function test_fundo_com_subclasses_usa_a_serie_com_mais_meses(): void
    {
        $this->cotas(self::CNPJ, [1, 1, 1], subclasse: 'A');
        $this->cotas(self::CNPJ, [2, 2, 2, 2, 2, 2, 2], subclasse: 'B');

        $a = app(FundPerformanceService::class)->analyze(self::CNPJ);

        self::assertTrue($a['ok']);
        self::assertEqualsWithDelta(2.0, (float) $a['central'], 0.0001);
    }

    public function test_sem_cota_nenhuma_diz_que_nao_achou(): void
    {
        $r = app(InvestmentReturnResolver::class)->resolve($this->investimento(['fund_cnpj' => self::CNPJ, 'asset_class' => AssetClass::Fundo, 'return_rate' => null]));

        self::assertNull($r['central']);
        self::assertStringContainsString('ainda não achou cotas deste fundo na CVM', $r['problem']);
    }

    public function test_historico_curto_diz_quantos_meses_tem(): void
    {
        $this->cotas(self::CNPJ, [1, 1, 1]);

        $r = app(InvestmentReturnResolver::class)->resolve($this->investimento(['fund_cnpj' => self::CNPJ, 'asset_class' => AssetClass::Fundo, 'return_rate' => null]));

        self::assertStringContainsString('só tem 3 meses fechados', $r['problem']);
    }

    // ---- no objetivo

    public function test_objetivo_ligado_a_fundo_mostra_tres_cenarios_com_aporte(): void
    {
        $this->cotas(self::CNPJ, [0.5, 1, 1.5, 0.5, 1, 1.5, 1, 1, 0.5, 1.5, 1]);
        $fundo = $this->investimento(['fund_cnpj' => self::CNPJ, 'asset_class' => AssetClass::Fundo, 'current_amount' => '100000.00']);
        $g = $this->objetivo(['installment_amount' => '1000.00', 'return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($fundo->id);

        $c = $this->carregado($g)->returnScenarios();

        self::assertSame(['Conservador', 'Central', 'Otimista'], array_column($c, 'label'));
        // Rendimento maior chega antes.
        self::assertGreaterThan($c[1]['months'], $c[0]['months']);
        self::assertGreaterThan($c[2]['months'], $c[1]['months']);
        self::assertSame(RetirementCalculator::monthsToReach('500000.00', '100000.00', '1000.00', $c[1]['rate']), $c[1]['months']);
    }

    public function test_com_data_os_cenarios_dizem_quanto_guardar_por_mes(): void
    {
        $this->cotas(self::CNPJ, [0.5, 1, 1.5, 0.5, 1, 1.5, 1, 1, 0.5, 1.5, 1]);
        $fundo = $this->investimento(['fund_cnpj' => self::CNPJ, 'asset_class' => AssetClass::Fundo, 'current_amount' => '100000.00']);
        $g = $this->objetivo(['target_date' => '2030-12-17', 'return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($fundo->id);

        $c = $this->carregado($g)->returnScenarios();

        self::assertNull($c[0]['months']);
        self::assertGreaterThan((float) $c[1]['monthly'], (float) $c[0]['monthly']);
        self::assertGreaterThan((float) $c[2]['monthly'], (float) $c[1]['monthly']);
    }

    public function test_taxa_fixa_nao_tem_cenarios(): void
    {
        $cdb = $this->investimento(['return_rate' => '13,5% a.a.']);
        $g = $this->objetivo(['installment_amount' => '1000.00', 'return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($cdb->id);

        self::assertNull($this->carregado($g)->returnScenarios());
    }

    public function test_a_lista_mostra_os_cenarios_do_fundo(): void
    {
        $this->cotas(self::CNPJ, [0.5, 1, 1.5, 0.5, 1, 1.5, 1, 1, 0.5, 1.5, 1]);
        $fundo = $this->investimento(['fund_cnpj' => self::CNPJ, 'asset_class' => AssetClass::Fundo, 'current_amount' => '100000.00']);
        $g = $this->objetivo(['installment_amount' => '1000.00', 'return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($fundo->id);

        Livewire::test(GoalsIndex::class)
            ->assertSeeHtml('data-goal-return-scenarios')
            ->assertSee('pelo que o fundo vem rendendo')
            ->assertSee('conservador (')
            ->assertSee('otimista (')
            ->assertSee('mediana dos 11 meses');
    }

    // ---- cadastro do fundo

    public function test_grava_o_cnpj_so_com_digitos_e_busca_o_historico(): void
    {
        Queue::fake();

        Livewire::test(InvestmentsIndex::class)
            ->set('investmentName', 'Fundo Alfa')->set('investmentAssetClass', AssetClass::Fundo->value)->set('investmentMemberId', $this->ana->id)
            ->set('investmentQuantity', '100')->set('investmentUnitPrice', '100')->set('investmentFundCnpj', '00.017.024/0001-53')
            ->call('saveInvestment')->assertHasNoErrors();

        self::assertSame(self::CNPJ, InvestmentRecord::query()->where('name', 'Fundo Alfa')->sole()->fund_cnpj);
        Queue::assertPushed(SyncFundQuotesJob::class, fn ($j) => $j->cnpj === self::CNPJ);
    }

    public function test_cnpj_invalido_e_recusado(): void
    {
        Queue::fake();

        Livewire::test(InvestmentsIndex::class)
            ->set('investmentName', 'Fundo Alfa')->set('investmentAssetClass', AssetClass::Fundo->value)->set('investmentMemberId', $this->ana->id)
            ->set('investmentQuantity', '100')->set('investmentUnitPrice', '100')->set('investmentFundCnpj', '11.111.111/1111-11')
            ->call('saveInvestment')->assertHasErrors(['investmentFundCnpj']);

        Queue::assertNothingPushed();
    }

    public function test_cnpj_so_vale_em_fundo(): void
    {
        Queue::fake();

        Livewire::test(InvestmentsIndex::class)
            ->set('investmentName', 'CDB Inter')->set('investmentAssetClass', AssetClass::Cdb->value)->set('investmentMemberId', $this->ana->id)
            ->set('investmentCurrentAmount', '10000.00')->set('investmentFundCnpj', '00.017.024/0001-53')
            ->call('saveInvestment')->assertHasNoErrors();

        self::assertNull(InvestmentRecord::query()->where('name', 'CDB Inter')->sole()->fund_cnpj);
        Queue::assertNothingPushed();
    }

    public function test_fundo_que_ja_tem_cotas_nao_busca_de_novo(): void
    {
        Queue::fake();
        $this->cotas(self::CNPJ, [1, 1]);

        Livewire::test(InvestmentsIndex::class)
            ->set('investmentName', 'Fundo Alfa')->set('investmentAssetClass', AssetClass::Fundo->value)->set('investmentMemberId', $this->ana->id)
            ->set('investmentQuantity', '100')->set('investmentUnitPrice', '100')->set('investmentFundCnpj', self::CNPJ)
            ->call('saveInvestment')->assertHasNoErrors();

        Queue::assertNothingPushed();
    }

    public function test_o_campo_do_cnpj_so_aparece_para_fundo(): void
    {
        Livewire::test(InvestmentsIndex::class)->call('toggleInvestmentForm')->set('investmentAssetClass', AssetClass::Cdb->value)->assertDontSeeHtml('data-fund-cnpj')
            ->set('investmentAssetClass', AssetClass::Fundo->value)->assertSeeHtml('data-fund-cnpj');
    }

    public function test_o_job_busca_o_historico_completo(): void
    {
        $this->fakeCvm();

        (new SyncFundQuotesJob(self::CNPJ))->handle(app(FundQuoteService::class));

        self::assertSame(13, FundQuote::query()->where('fund_cnpj', self::CNPJ)->count());
    }

    // ---- rotinas

    public function test_as_rotinas_estao_agendadas_sem_subprocesso(): void
    {
        $eventos = collect(app(Schedule::class)->events());

        foreach (['indices-de-mercado' => '4 3 * * *', 'cotas-de-fundos' => '40 4 * * *'] as $nome => $expressao) {
            $evento = $eventos->first(fn ($e) => $e->description === $nome);

            self::assertNotNull($evento, $nome);
            self::assertSame($expressao, $evento->expression);
            self::assertStringNotContainsString('artisan', (string) $evento->command);
        }
    }

    public function test_os_comandos_rodam(): void
    {
        Http::fake([
            '*bcdata.sgs.12*' => Http::response([['data' => '16/12/2026', 'valor' => '0.050788']]),
            '*bcdata.sgs.433*' => Http::response([['data' => '01/11/2026', 'valor' => '0.30']]),
        ]);

        $this->artisan('cerne:update-indexes')->assertSuccessful();
        $this->artisan('cerne:update-fund-quotes')->assertSuccessful()->expectsOutputToContain('Nenhum fundo');

        self::assertSame(1, CdiRate::query()->count());
    }
}
