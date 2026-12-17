<?php

namespace Tests\Feature;

use App\Enums\GoalStatus;
use App\Enums\MemberRole;
use App\Enums\Necessity;
use App\Enums\RetirementCostSource;
use App\Livewire\Goals\GoalsIndex;
use App\Models\ExpenseRecord;
use App\Models\FinancialProfile;
use App\Models\Goal;
use App\Models\GoalRetirementRule;
use App\Models\ProfileMember;
use App\Models\SelicRate;
use App\Models\User;
use App\Services\RetirementGoalService;
use App\Services\SelicRateService;
use App\Support\ProfileContext;
use App\Support\Retirement\RetirementCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Objetivo de aposentadoria: o valor é CALCULADO (custo de vida + % a mais, rendimento da Selic ou informado, menos IR e margem de
 * segurança), a Selic vem do Banco Central uma vez por dia e o custo médio respeita a privacidade do casal.
 */
class RetirementGoalTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private ProfileMember $ana;

    private ProfileMember $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pt_BR');

        $usuarioAna = User::factory()->create();
        $usuarioBruno = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->couple()->create(['owner_user_id' => $usuarioAna->id]);
        $this->ana = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuarioAna->id, 'role' => MemberRole::Primary, 'name' => 'Ana']);
        $this->bruno = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $usuarioBruno->id, 'role' => MemberRole::Secondary, 'name' => 'Bruno']);

        $this->actingAs($usuarioAna);
        app(ProfileContext::class)->set($this->perfil, $this->ana);
    }

    private function selic(string $anual, ?string $data = null): void
    {
        SelicRate::query()->updateOrCreate(['rate_date' => $data ?? today()->toDateString()], ['annual_percent' => $anual, 'source' => 'teste']);
    }

    private function gasto(string $valor, Necessity $necessidade = Necessity::Discretionary, array $campos = [], int $mesesAtras = 1): ExpenseRecord
    {
        // Aporte em investimento não tem subcategoria (a fábrica põe uma por padrão).
        $extra = $necessidade === Necessity::Investment ? ['subcategory_id' => null] : [];

        return ExpenseRecord::factory()->for($this->perfil, 'profile')->create(array_merge($extra, [
            'amount' => $valor,
            'necessity' => $necessidade,
            'expense_date' => now()->startOfMonth()->subMonthsNoOverflow($mesesAtras)->addDays(9),
        ], $campos));
    }

    /** Preenche o formulário com custo e taxa informados (10.800 de custo, 30% a mais, 1,08% ao mês) e abre o cadastro. */
    private function formulario(array $campos = [])
    {
        $tela = Livewire::test(GoalsIndex::class)->call('openForm')
            ->set('name', 'Aposentadoria')->set('isRetirement', true)->set('targetDate', now()->addYears(10)->toDateString())
            ->set('retCostSource', 'manual')->set('retManualCost', '10800,00')->set('retExtraPercent', '30')
            ->set('retRateSource', 'manual')->set('retManualRate', '1,08');

        foreach ($campos as $campo => $valor) {
            $tela->set($campo, $valor);
        }

        return $tela;
    }

    // ---- a conta

    public function test_a_conta_do_exemplo_fecha_em_um_milhao_setecentos_e_trinta_e_tres_mil(): void
    {
        $plano = RetirementCalculator::plan('10800.00', '30', '1.08', '15', '10');

        self::assertSame('14040.00', $plano['desired_net']);
        self::assertSame('18720.00', $plano['gross_needed']);
        self::assertSame('4680.00', $plano['deductions']);
        self::assertSame('1733333.33', $plano['amount']);
        // Conferindo ao contrário: o montante a 1,08% rende o bruto (com a folga de um centavo do arredondamento).
        self::assertEqualsWithDelta(18720.0, (float) $plano['amount'] * 0.0108, 0.01);
    }

    public function test_sem_percentual_a_mais_a_renda_e_so_o_custo_de_vida(): void
    {
        $plano = RetirementCalculator::plan('15000.00', '0', '1.08', '15', '10');

        self::assertSame('15000.00', $plano['desired_net']);
        self::assertSame('1851851.85', $plano['amount']);
    }

    public function test_um_milhao_rende_o_que_o_exemplo_do_dono_previa(): void
    {
        // R$ 1.000.000 a 1,08% rendem R$ 10.800 e, tirados 25%, sobram R$ 8.100; para chegar a R$ 10.800 líquidos o montante é R$ 1.333.333,33.
        $plano = RetirementCalculator::plan('10800.00', '0', '1.08', '15', '10');

        self::assertSame('1333333.33', $plano['amount']);
    }

    public function test_conta_sem_sentido_nao_calcula(): void
    {
        self::assertNull(RetirementCalculator::plan('0.00', '30', '1.08', '15', '10'));
        self::assertNull(RetirementCalculator::plan('10800.00', '30', '0', '15', '10'));
        self::assertNull(RetirementCalculator::plan('10800.00', '30', '1.08', '60', '40'), 'retenção de 100% ou mais');
    }

    public function test_a_selic_anual_vira_taxa_mensal_composta(): void
    {
        self::assertSame('1.0794', RetirementCalculator::monthlyFromAnnual('13.75'));
        self::assertSame('0.7974', RetirementCalculator::monthlyFromAnnual('10.00'));
    }

    // ---- a Selic do Banco Central

    public function test_a_rotina_grava_a_meta_selic_do_dia_e_nao_duplica(): void
    {
        Http::fake(['api.bcb.gov.br/*' => Http::response([['data' => '17/12/2026', 'valor' => '13.75']])]);

        $r = app(SelicRateService::class)->update();
        app(SelicRateService::class)->update();

        self::assertSame('13.7500', $r['annual']);
        self::assertSame('1.0794', $r['monthly']);
        self::assertSame(1, SelicRate::query()->count(), 'índice único por dia');
        self::assertSame('1.0794', app(SelicRateService::class)->monthlyPercent());
        self::assertTrue(app(SelicRateService::class)->isFresh());
    }

    public function test_se_o_banco_central_nao_responde_vale_a_ultima_taxa(): void
    {
        $this->selic('14.9000', today()->subDay()->toDateString());
        Http::fake(['api.bcb.gov.br/*' => Http::response('erro', 500)]);

        self::assertNull(app(SelicRateService::class)->update());
        self::assertSame('14.9000', app(SelicRateService::class)->latestAnnual());
    }

    public function test_resposta_estragada_do_banco_central_nao_vira_taxa(): void
    {
        Http::fake(['api.bcb.gov.br/*' => Http::response([['data' => '17/12/2026', 'valor' => '1375']])]);

        self::assertNull(app(SelicRateService::class)->update());
        self::assertSame(0, SelicRate::query()->count());
    }

    public function test_taxa_velha_nao_esta_em_dia(): void
    {
        $this->selic('13.7500', today()->subDays(10)->toDateString());

        self::assertFalse(app(SelicRateService::class)->isFresh());
    }

    public function test_o_comando_e_a_rotina_existem(): void
    {
        Http::fake(['api.bcb.gov.br/*' => Http::response([['data' => '17/12/2026', 'valor' => '13.75']])]);

        $this->artisan('cerne:update-selic')->assertSuccessful();

        self::assertSame(1, SelicRate::query()->count());
        self::assertNotNull(collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => $e->description === 'selic'), 'a rotina selic está agendada');
    }

    // ---- o objetivo

    public function test_cadastrar_a_aposentadoria_calcula_o_valor_e_guarda_a_regra(): void
    {
        $this->formulario()->call('save')->assertHasNoErrors();

        $objetivo = Goal::query()->with('retirementRule')->sole();
        self::assertSame('1733333.33', (string) $objetivo->estimated_value);
        self::assertTrue($objetivo->isRetirement());
        self::assertSame(RetirementCostSource::Manual, $objetivo->retirementRule->cost_source);
        self::assertSame('10800.00', (string) $objetivo->retirementRule->manual_cost);
        self::assertSame('30.00', (string) $objetivo->retirementRule->extra_percent);
        self::assertSame('1.0800', (string) $objetivo->retirementRule->monthly_rate);
        self::assertSame('15.00', (string) $objetivo->retirementRule->tax_percent);
        self::assertSame('10.00', (string) $objetivo->retirementRule->safety_percent);
    }

    public function test_o_quadro_ao_salvar_mostra_o_passo_a_passo(): void
    {
        $linhas = $this->formulario()->viewData('goalConsequence');
        $texto = implode(' ', $linhas);

        self::assertStringContainsString('renda líquida desejada de R$ 14.040,00', $texto);
        self::assertStringContainsString('mais 30,00%', $texto);
        self::assertStringContainsString('Tirando 25,00% do rendimento', $texto);
        self::assertStringContainsString('Montante necessário: R$ 1.733.333,33', $texto);
        self::assertStringContainsString('R$ 18.720,00 por mês', $texto);
    }

    public function test_com_a_selic_o_rendimento_vem_da_taxa_do_dia_e_o_valor_acompanha_a_selic(): void
    {
        $this->selic('13.7500');

        $this->formulario(['retRateSource' => 'selic'])->call('save')->assertHasNoErrors();

        $objetivo = Goal::query()->sole();
        $esperado = RetirementCalculator::plan('10800.00', '30', '1.0794', '15', '10')['amount'];
        self::assertSame($esperado, (string) $objetivo->estimated_value);
        self::assertSame('1.0794', (string) GoalRetirementRule::query()->sole()->monthly_rate);

        // A Selic muda; a rotina diária refaz o valor sem perfil nenhum na requisição.
        $this->selic('15.0000');
        app(ProfileContext::class)->clear();

        self::assertSame(1, app(RetirementGoalService::class)->refreshAll());

        $depois = Goal::withoutGlobalScopes()->sole();
        $mensal = RetirementCalculator::monthlyFromAnnual('15.0000');
        self::assertSame(RetirementCalculator::plan('10800.00', '30', $mensal, '15', '10')['amount'], (string) $depois->estimated_value);
        self::assertNotSame($esperado, (string) $depois->estimated_value);

        // Rodar de novo com a mesma taxa não altera mais nada.
        self::assertSame(0, app(RetirementGoalService::class)->refreshAll());
    }

    public function test_taxa_informada_nao_muda_com_a_selic(): void
    {
        $this->formulario()->call('save')->assertHasNoErrors();
        $this->selic('20.0000');
        app(ProfileContext::class)->clear();

        self::assertSame(0, app(RetirementGoalService::class)->refreshAll());
        self::assertSame('1733333.33', (string) Goal::withoutGlobalScopes()->sole()->estimated_value);
    }

    public function test_sem_selic_disponivel_pede_uma_taxa(): void
    {
        $tela = $this->formulario(['retRateSource' => 'selic'])->call('save');

        $tela->assertHasErrors(['retCostSource']);
        self::assertStringContainsString('Selic de hoje ainda não está disponível', $tela->errors()->first('retCostSource'));
        self::assertSame(0, Goal::query()->count());
    }

    public function test_numeros_invalidos_voltam_como_erro_e_nada_e_gravado(): void
    {
        $this->formulario(['retManualCost' => 'abc'])->call('save')->assertHasErrors(['retManualCost']);
        $this->formulario(['retExtraPercent' => 'muito'])->call('save')->assertHasErrors(['retExtraPercent']);
        $this->formulario(['retTax' => '60', 'retSafety' => '40'])->call('save')->assertHasErrors(['retCostSource']);

        self::assertSame(0, Goal::query()->count());
    }

    public function test_aposentadoria_nao_se_liga_a_consorcio(): void
    {
        $this->formulario(['linkType' => 'debt'])->call('save')->assertHasErrors(['linkType']);

        self::assertSame(0, Goal::query()->count());
    }

    public function test_o_objetivo_de_aposentadoria_avanca_pelos_investimentos_ligados(): void
    {
        $investimento = \App\Models\InvestmentRecord::factory()->for($this->perfil, 'profile')->create([
            'current_amount' => '866666.67', 'invested_amount' => '800000.00', 'member_id' => $this->ana->id, 'is_private' => false,
        ]);

        $this->formulario(['linkType' => 'investment', 'linkedInvestmentIds' => [$investimento->id]])->call('save')->assertHasNoErrors();

        $objetivo = Goal::query()->sole();
        self::assertSame(50.0, round($objetivo->progressPercentage(), 1));
    }

    public function test_editar_carrega_a_regra_e_desligar_apaga_a_regra_mas_mantem_o_valor(): void
    {
        $this->formulario()->call('save');
        $objetivo = Goal::query()->sole();

        $tela = Livewire::test(GoalsIndex::class)->call('edit', $objetivo->id);
        $tela->assertSet('isRetirement', true)->assertSet('retCostSource', 'manual')->assertSet('retManualCost', '10800.00')
            ->assertSet('retExtraPercent', '30')->assertSet('retManualRate', '1,08')->assertSet('retTax', '15')->assertSet('retSafety', '10');

        $tela->set('isRetirement', false)->set('estimatedValue', '2000000,00')->call('save')->assertHasNoErrors();

        self::assertSame(0, GoalRetirementRule::query()->count());
        self::assertSame('2000000.00', (string) Goal::query()->sole()->estimated_value);
    }

    public function test_a_lista_mostra_a_aposentadoria_e_o_montante(): void
    {
        $this->formulario()->call('save');

        Livewire::test(GoalsIndex::class)
            ->assertSee('aposentadoria')
            ->assertSee('renda líquida de R$ 14.040,00 por mês')
            ->assertSee('R$ 1.733.333,33');
    }

    public function test_excluir_o_objetivo_leva_a_regra_junto(): void
    {
        $this->formulario()->call('save');
        $objetivo = Goal::query()->sole();

        Livewire::test(GoalsIndex::class)->call('delete', $objetivo->id);

        self::assertSame(0, GoalRetirementRule::query()->count());
    }

    // ---- custo médio e privacidade

    private function historico(): void
    {
        // Mês passado: essencial 3.000 e supérfluo 2.000 da família; 1.000 de aporte, um estorno de 500 e 800 ocultos do Bruno.
        $this->gasto('3000.00', Necessity::Essential);
        $this->gasto('2000.00', Necessity::Discretionary);
        $this->gasto('1000.00', Necessity::Investment);
        $this->gasto('500.00', Necessity::Discretionary, ['is_refund' => true]);
        $this->gasto('800.00', Necessity::Discretionary, ['member_id' => $this->bruno->id, 'is_private' => true]);
        // Dois meses atrás: 3.000 essencial e 3.000 supérfluo.
        $this->gasto('3000.00', Necessity::Essential, [], 2);
        $this->gasto('3000.00', Necessity::Discretionary, [], 2);
        // O mês de hoje nunca entra na média (está incompleto).
        $this->gasto('9999.00', Necessity::Essential, ['expense_date' => now()->startOfMonth()->addDay()], 0);
    }

    public function test_a_media_do_total_ignora_aporte_estorno_oculto_e_o_mes_de_hoje(): void
    {
        $this->historico();
        $servico = app(RetirementGoalService::class);

        // Meses fechados: (3.000 + 2.000) e (3.000 + 3.000) = 5.000 e 6.000 -> 5.500. O oculto do Bruno não entra no número do casal.
        self::assertSame('5500.00', $servico->averageCost(RetirementCostSource::AverageTotal, null, false));
        self::assertSame('3000.00', $servico->averageCost(RetirementCostSource::AverageEssential, null, false));
        self::assertSame('0.00', $servico->averageCost(RetirementCostSource::Manual, null, false));
    }

    public function test_o_oculto_so_conta_no_objetivo_privado_da_propria_pessoa(): void
    {
        $this->historico();
        $servico = app(RetirementGoalService::class);

        // Objetivo do Bruno visível ao casal: o que é da família e o que ele não ocultou (o oculto dele fica de fora).
        self::assertSame('5500.00', $servico->averageCost(RetirementCostSource::AverageTotal, $this->bruno->id, false));
        // Objetivo privado do Bruno: a família mais os lançamentos dele por inteiro, ocultos inclusive (5.800 e 6.000).
        self::assertSame('5900.00', $servico->averageCost(RetirementCostSource::AverageTotal, $this->bruno->id, true));
        // O objetivo da Ana não enxerga o oculto do Bruno.
        self::assertSame('5500.00', $servico->averageCost(RetirementCostSource::AverageTotal, $this->ana->id, false));
    }

    public function test_media_sem_historico_pede_o_custo_a_mao(): void
    {
        $this->selic('13.7500');

        $tela = $this->formulario(['retCostSource' => 'average_total'])->call('save');

        $tela->assertHasErrors(['retCostSource']);
        self::assertStringContainsString('Ainda não há gastos nos meses fechados', $tela->errors()->first('retCostSource'));
    }

    public function test_cadastrar_pela_media_guarda_a_foto_do_custo_e_o_valor(): void
    {
        $this->historico();
        $this->selic('13.7500');

        $this->formulario(['retCostSource' => 'average_total', 'retRateSource' => 'selic'])->call('save')->assertHasNoErrors();

        $regra = GoalRetirementRule::query()->sole();
        self::assertSame('5500.00', (string) $regra->base_cost);
        self::assertNotNull($regra->base_cost_at);
        self::assertSame(RetirementCalculator::plan('5500.00', '30', '1.0794', '15', '10')['amount'], (string) Goal::query()->sole()->estimated_value);
    }

    public function test_ao_abrir_a_tela_a_media_acompanha_os_gastos_novos(): void
    {
        $this->historico();
        $this->selic('13.7500');
        $this->formulario(['retCostSource' => 'average_total', 'retRateSource' => 'selic'])->call('save');
        $antes = (string) Goal::query()->sole()->estimated_value;

        // Chegou um gasto novo num mês fechado: ao abrir a tela de objetivos, o custo e o valor são refeitos.
        $this->gasto('6000.00', Necessity::Essential, [], 1);
        Livewire::test(GoalsIndex::class);

        self::assertSame('8500.00', (string) GoalRetirementRule::query()->sole()->base_cost);
        self::assertNotSame($antes, (string) Goal::query()->sole()->estimated_value);
    }

    public function test_a_regra_de_um_objetivo_privado_nao_aparece_para_o_conjuge(): void
    {
        $this->actingAs($this->bruno->user);
        app(ProfileContext::class)->set($this->perfil, $this->bruno);
        $this->formulario(['isPrivate' => true])->call('save')->assertHasNoErrors();
        self::assertSame(1, GoalRetirementRule::query()->count());

        $this->actingAs($this->ana->user);
        app(ProfileContext::class)->set($this->perfil, $this->ana);

        self::assertSame(0, GoalRetirementRule::query()->count(), 'a regra herda a privacidade do objetivo');
        self::assertSame(0, Goal::query()->count());
    }

    public function test_objetivo_conquistado_nao_e_recalculado_pela_rotina(): void
    {
        $this->selic('13.7500');
        $this->formulario(['retRateSource' => 'selic'])->call('save');
        Goal::query()->sole()->update(['status' => GoalStatus::Achieved]);
        $antes = (string) Goal::query()->sole()->estimated_value;

        $this->selic('18.0000');
        app(ProfileContext::class)->clear();

        self::assertSame(0, app(RetirementGoalService::class)->refreshAll());
        self::assertSame($antes, (string) Goal::withoutGlobalScopes()->sole()->estimated_value);
    }
}
