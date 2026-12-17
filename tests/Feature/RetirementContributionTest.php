<?php

namespace Tests\Feature;

use App\Enums\ConsultantClientStatus;
use App\Enums\FundingMethod;
use App\Enums\GoalStatus;
use App\Enums\MemberRole;
use App\Enums\Necessity;
use App\Livewire\Goals\GoalsIndex;
use App\Models\BudgetRule;
use App\Models\ConsultantClient;
use App\Models\ExpenseCategory;
use App\Models\FinancialProfile;
use App\Models\Goal;
use App\Models\GoalRetirementRule;
use App\Models\IncomeRecord;
use App\Models\ProfileMember;
use App\Models\User;
use App\Notifications\RetirementFundingGap;
use App\Services\BudgetRuleService;
use App\Services\GoalAllocationService;
use App\Services\RetirementFundingService;
use App\Support\Budget\BudgetStructure;
use App\Support\ProfileContext;
use App\Support\Retirement\RetirementCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Aposentadoria, segunda parte: quanto guardar por mês até a data (juros sobre juros, Selic cheia, sem retirar nada), a comparação com o que a regra de
 * orçamento reserva a Objetivos e o aviso, na tela e a cada 7 dias, para a pessoa e para o consultor vinculado. Hoje é 12/11/2026.
 */
class RetirementContributionTest extends TestCase
{
    use RefreshDatabase;

    private FinancialProfile $perfil;

    private ProfileMember $ana;

    private ProfileMember $bruno;

    private User $usuarioAna;

    private User $usuarioBruno;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pt_BR');
        $this->travelTo(CarbonImmutable::parse('2026-11-12 09:00:00'));

        $this->usuarioAna = User::factory()->create();
        $this->usuarioBruno = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->couple()->create(['owner_user_id' => $this->usuarioAna->id]);
        $this->ana = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->usuarioAna->id, 'role' => MemberRole::Primary, 'name' => 'Ana']);
        $this->bruno = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->usuarioBruno->id, 'role' => MemberRole::Secondary, 'name' => 'Bruno']);

        $this->actingAs($this->usuarioAna);
        app(ProfileContext::class)->set($this->perfil, $this->ana);

        foreach (['Seguro de Vida', 'Reserva de Paz', 'Reserva de Oportunidade', 'Previdência Privada', 'Ações', 'FIIs', 'Consórcio', 'Poupança', 'Fundos', 'Cripto'] as $nome) {
            ExpenseCategory::factory()->shared()->create(['name' => $nome, 'necessity' => Necessity::Investment]);
        }
    }

    /** O custo manual de R$ 10.800 com 30% a mais e 1,08% ao mês dá o montante de R$ 1.733.333,33. */
    private function aposentadoria(array $objetivo = [], string $custo = '10800.00', ?ProfileMember $dono = null): Goal
    {
        $plano = RetirementCalculator::plan($custo, '30', '1.08', '15', '10');

        $g = Goal::create(array_merge([
            'name' => 'Aposentadoria', 'priority' => 1, 'estimated_value' => $plano['amount'], 'current_amount' => '0.00', 'funding_method' => FundingMethod::LumpSum,
            'status' => GoalStatus::Active, 'created_by_user_id' => auth()->id(), 'member_id' => $dono?->id,
            'target_date' => CarbonImmutable::now()->addMonths(120)->toDateString(),
        ], $objetivo));

        GoalRetirementRule::create([
            'goal_id' => $g->id, 'profile_id' => $this->perfil->id, 'cost_source' => 'manual', 'manual_cost' => $custo, 'extra_percent' => '30', 'rate_source' => 'manual',
            'manual_monthly_rate' => '1.08', 'tax_percent' => '15', 'safety_percent' => '10', 'monthly_rate' => '1.0800',
        ]);

        return $g;
    }

    private function regraDeOrcamento(string $receita = '20000.00'): void
    {
        BudgetRule::create(['profile_id' => $this->perfil->id, 'effective_year' => 2026, 'effective_month' => 11, 'structure' => BudgetStructure::normalize(BudgetStructure::default())]);
        IncomeRecord::factory()->create(['profile_id' => $this->perfil->id, 'member_id' => null, 'amount' => $receita, 'received_date' => '2026-11-05']);
    }

    private function formulario(array $campos = [])
    {
        $tela = Livewire::test(GoalsIndex::class)->call('openForm')
            ->set('name', 'Aposentadoria')->set('isRetirement', true)->set('targetDate', '2036-11-12')
            ->set('retCostSource', 'manual')->set('retManualCost', '10800,00')->set('retExtraPercent', '30')
            ->set('retRateSource', 'manual')->set('retManualRate', '1,08');

        foreach ($campos as $campo => $valor) {
            $tela->set($campo, $valor);
        }

        return $tela;
    }

    // ------------------------------------------------------------------ a conta do aporte

    public function test_o_aporte_mensal_rende_juros_sobre_juros_e_desconta_o_que_ja_esta_guardado(): void
    {
        // Montante do exemplo, 10 anos, Selic cheia de 1,08% ao mês.
        self::assertSame('7119.65', RetirementCalculator::monthlyContribution('1733333.33', '0.00', '1.08', 120));
        self::assertSame('4138.15', RetirementCalculator::monthlyContribution('1733333.33', '200000.00', '1.08', 120));

        // O aporte, rendendo, tem de fechar no montante: saldo x fator + aporte x (fator - 1) / taxa.
        $fator = (1.0108) ** 120;
        $fechamento = 200000 * $fator + 4138.15 * ($fator - 1) / 0.0108;
        self::assertEqualsWithDelta(1733333.33, $fechamento, 5.0);

        // Sem rendimento é a divisão simples; saldo que, só rendendo, já chega lá não pede aporte.
        self::assertSame('100.00', RetirementCalculator::monthlyContribution('1200.00', '0.00', '0', 12));
        self::assertSame('0.00', RetirementCalculator::monthlyContribution('1000.00', '5000.00', '1', 12));
        self::assertSame('0.00', RetirementCalculator::monthlyContribution('1000.00', '1000.00', '0', 12));
    }

    public function test_o_aporte_com_rendimento_e_menor_que_sem_rendimento(): void
    {
        $com = RetirementCalculator::monthlyContribution('1733333.33', '200000.00', '1.08', 120);
        $sem = RetirementCalculator::monthlyContribution('1733333.33', '200000.00', '0', 120);

        self::assertSame('12777.78', $sem);
        self::assertTrue(bccomp($com, $sem, 2) < 0);
    }

    public function test_o_objetivo_de_aposentadoria_pede_o_aporte_com_rendimento_e_o_comum_a_divisao_simples(): void
    {
        $aposentadoria = $this->aposentadoria(['current_amount' => '200000.00']);
        $comum = Goal::create([
            'name' => 'Carro', 'priority' => 2, 'estimated_value' => '120000.00', 'current_amount' => '0.00', 'funding_method' => FundingMethod::LumpSum,
            'status' => GoalStatus::Active, 'created_by_user_id' => auth()->id(), 'target_date' => CarbonImmutable::now()->addMonths(120)->toDateString(),
        ]);

        $lista = Goal::query()->active()->byPriority()->withContributionTotal()->withInvestmentCount()->with('investments', 'linkedDebt', 'retirementRule')->get()->keyBy('id');

        self::assertSame('4138.15', $lista[$aposentadoria->id]->monthlyNeeded());
        self::assertSame('1000.00', $lista[$comum->id]->monthlyNeeded());
    }

    // ------------------------------------------------------------------ o formulário

    public function test_a_data_da_aposentadoria_e_obrigatoria_e_precisa_ser_futura(): void
    {
        $this->formulario(['targetDate' => ''])->call('save')
            ->assertHasErrors(['targetDate' => 'required']);

        $this->formulario(['targetDate' => '2026-11-12'])->call('save')
            ->assertHasErrors(['targetDate' => 'after']);

        $this->formulario(['targetDate' => '2020-01-01'])->call('save')
            ->assertSee('A data da aposentadoria precisa ser futura.');

        self::assertSame(0, Goal::query()->count());
    }

    public function test_outro_objetivo_continua_com_a_data_opcional(): void
    {
        Livewire::test(GoalsIndex::class)->call('openForm')
            ->set('name', 'Viagem')->set('estimatedValue', '5000,00')->set('targetDate', '')
            ->call('save')
            ->assertHasNoErrors();

        self::assertSame(1, Goal::query()->count());
    }

    public function test_o_formulario_mostra_a_idade_na_data_da_aposentadoria(): void
    {
        $this->ana->update(['birthdate' => '1990-06-15']);

        $this->formulario(['memberId' => $this->ana->id, 'targetDate' => '2056-06-15'])
            ->assertSeeHtml('data-retirement-age')
            ->assertSee('Ana terá 66 anos nesta data.');

        // Um dia antes do aniversário ainda é a idade anterior.
        $this->formulario(['memberId' => $this->ana->id, 'targetDate' => '2056-06-14'])
            ->assertSee('Ana terá 65 anos nesta data.');
    }

    public function test_sem_data_de_nascimento_o_formulario_pede_o_cadastro_em_minha_conta(): void
    {
        $this->ana->update(['birthdate' => null]);

        $this->formulario(['memberId' => $this->ana->id])
            ->assertSeeHtml('data-retirement-birthdate-missing')
            ->assertSee('Cadastre a data de nascimento')
            ->assertSeeHtml(route('my-account'))
            ->assertDontSeeHtml('data-retirement-age');
    }

    public function test_quem_nao_deixa_renda_a_mais_recebe_o_aviso_da_inflacao(): void
    {
        $aviso = GoalsIndex::INFLATION_WARNING;

        $this->formulario(['retExtraPercent' => '0'])->assertSeeHtml('data-retirement-inflation-warning');
        self::assertStringContainsString('perder poder de compra com a inflação', $aviso);
        self::assertStringContainsString('usar o principal guardado', $aviso);
        self::assertContains($aviso, $this->formulario(['retExtraPercent' => '0'])->viewData('goalConsequence'));

        $this->formulario(['retExtraPercent' => '30'])->assertDontSeeHtml('data-retirement-inflation-warning');
        self::assertNotContains($aviso, $this->formulario(['retExtraPercent' => '30'])->viewData('goalConsequence'));
    }

    public function test_o_ao_salvar_diz_quanto_guardar_por_mes_e_o_que_acontece_se_a_regra_nao_couber(): void
    {
        $texto = implode(' ', $this->formulario()->viewData('goalConsequence'));

        self::assertStringContainsString('é preciso guardar cerca de R$ 7.119,65 por mês', $texto);
        self::assertStringContainsString('1,0800% ao mês', $texto);
        self::assertStringContainsString('juros sobre juros e sem retirar nada até lá', $texto);
        self::assertStringContainsString('a cada 7 dias para você e para o seu consultor', $texto);
    }

    public function test_salvar_a_aposentadoria_guarda_a_data_e_a_lista_mostra_o_aporte(): void
    {
        $this->formulario()->call('save')->assertHasNoErrors();

        $g = Goal::query()->sole();
        self::assertSame('2036-11-12', $g->target_date->toDateString());

        Livewire::test(GoalsIndex::class)
            ->assertSeeHtml('data-retirement-contribution')
            ->assertSee('guarde cerca de R$ 7.119,65 por mês')
            ->assertSee('ideal R$ 7.119,65/mês');
    }

    // ------------------------------------------------------------------ a regra de orçamento comporta?

    public function test_aporte_maior_que_o_balde_da_regra_vira_falta_e_a_tela_mostra_a_faixa_de_ajuste(): void
    {
        $this->regraDeOrcamento();
        $g = $this->aposentadoria();

        $balde = GoalAllocationService::poolFrom(app(BudgetRuleService::class)->report(2026, 11));
        $faltas = app(RetirementFundingService::class)->shortfalls();

        self::assertNotNull($balde);
        self::assertSame([$g->id], array_keys($faltas));
        self::assertSame('7119.65', $faltas[$g->id]['needed']);
        self::assertSame($balde, $faltas[$g->id]['reserved']);
        self::assertSame(bcsub('7119.65', $balde, 2), $faltas[$g->id]['missing']);

        Livewire::test(GoalsIndex::class)
            ->assertSeeHtml('data-retirement-shortfall')
            ->assertSee('Ajuste necessário.')
            ->assertSee('o aporte necessário é de R$ 7.119,65 por mês')
            ->assertSee('a cada 7 dias')
            ->assertSeeHtml(route('budget.index'));
    }

    public function test_aporte_que_cabe_no_balde_nao_gera_faixa_nem_aviso(): void
    {
        $this->regraDeOrcamento();
        $this->aposentadoria([], '700.00');

        self::assertSame([], app(RetirementFundingService::class)->shortfalls());

        Livewire::test(GoalsIndex::class)->assertDontSeeHtml('data-retirement-shortfall');
    }

    public function test_sem_regra_de_orcamento_ou_sem_receita_no_mes_nao_ha_com_o_que_comparar(): void
    {
        $this->aposentadoria();
        self::assertSame([], app(RetirementFundingService::class)->shortfalls(), 'sem regra');

        BudgetRule::create(['profile_id' => $this->perfil->id, 'effective_year' => 2026, 'effective_month' => 11, 'structure' => BudgetStructure::normalize(BudgetStructure::default())]);
        self::assertSame([], app(RetirementFundingService::class)->shortfalls(), 'sem receita no mês');

        Livewire::test(GoalsIndex::class)->assertDontSeeHtml('data-retirement-shortfall');
    }

    public function test_objetivo_de_prioridade_maior_toma_o_balde_primeiro(): void
    {
        $this->regraDeOrcamento();
        $this->aposentadoria(['priority' => 2], '700.00');
        $carro = Goal::create([
            'name' => 'Carro', 'priority' => 1, 'estimated_value' => '600000.00', 'current_amount' => '0.00', 'funding_method' => FundingMethod::LumpSum,
            'status' => GoalStatus::Active, 'created_by_user_id' => auth()->id(), 'target_date' => CarbonImmutable::now()->addMonths(60)->toDateString(),
        ]);

        // O carro (prioridade 1) consome o balde inteiro; a aposentadoria pequena, que sozinha caberia, fica sem reserva.
        $faltas = app(RetirementFundingService::class)->shortfalls();

        self::assertCount(1, $faltas);
        self::assertSame('0.00', array_values($faltas)[0]['reserved']);
        self::assertNotNull($carro->id);
    }

    // ------------------------------------------------------------------ o aviso a cada 7 dias

    public function test_a_rotina_avisa_a_pessoa_e_so_repete_depois_de_sete_dias(): void
    {
        Notification::fake();
        $this->regraDeOrcamento();
        $g = $this->aposentadoria();
        $servico = app(RetirementFundingService::class);

        self::assertSame(2, $servico->notifyShortfalls(), 'Ana e Bruno dividem o objetivo do casal');
        Notification::assertSentTo($this->usuarioAna, RetirementFundingGap::class, fn ($n) => $n->goalId === $g->id && str_contains($n->message, 'o aporte necessário é de R$ 7.119,65 por mês'));
        Notification::assertSentTo($this->usuarioBruno, RetirementFundingGap::class);

        // Mesmo dia, de novo (agendador repetido ou concorrente), e até o sexto dia: nada.
        self::assertSame(0, $servico->notifyShortfalls());
        $this->travelTo(CarbonImmutable::parse('2026-11-15 09:00:00'));
        self::assertSame(0, $servico->notifyShortfalls());
        $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00'));
        self::assertSame(0, $servico->notifyShortfalls());

        // No sétimo dia o aviso volta, e de novo sete dias depois, enquanto nada for ajustado.
        $this->travelTo(CarbonImmutable::parse('2026-11-19 09:00:00'));
        self::assertSame(2, $servico->notifyShortfalls());
        self::assertSame(0, $servico->notifyShortfalls());
        $this->travelTo(CarbonImmutable::parse('2026-11-26 09:00:00'));
        self::assertSame(2, $servico->notifyShortfalls());

        self::assertSame(6, DB::table('engagement_reminders')->where('subject_type', 'retirement_goal')->count());
    }

    public function test_ajustar_a_regra_ou_o_objetivo_encerra_o_aviso_sozinho(): void
    {
        Notification::fake();
        $this->regraDeOrcamento();
        $g = $this->aposentadoria();
        $servico = app(RetirementFundingService::class);

        self::assertSame(2, $servico->notifyShortfalls());

        // O objetivo passa a pedir pouco (custo menor): na rodada seguinte, mesmo passados 7 dias, ninguém é avisado.
        $g->retirementRule->update(['manual_cost' => '700.00']);
        $g->update(['estimated_value' => RetirementCalculator::plan('700.00', '30', '1.08', '15', '10')['amount']]);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00'));
        self::assertSame(0, $servico->notifyShortfalls());
    }

    public function test_o_consultor_vinculado_recebe_o_aviso_com_o_nome_do_cliente(): void
    {
        Notification::fake();
        $this->regraDeOrcamento();
        $this->aposentadoria();

        $consultor = User::factory()->consultant()->create();
        ConsultantClient::factory()->create(['consultant_id' => $consultor->id, 'client_id' => $this->usuarioAna->id, 'status' => ConsultantClientStatus::Active]);

        $outroConsultor = User::factory()->consultant()->create();
        ConsultantClient::factory()->create(['consultant_id' => $outroConsultor->id, 'client_id' => $this->usuarioAna->id, 'status' => ConsultantClientStatus::Inactive]);

        self::assertSame(3, app(RetirementFundingService::class)->notifyShortfalls());

        $cliente = \App\Support\ClientDisplayName::forProfile($this->perfil->fresh()->load('owner'));
        Notification::assertSentTo($consultor, RetirementFundingGap::class, fn ($n) => $n->goalName === $cliente.' · Aposentadoria' && str_starts_with($n->message, $cliente.': para chegar a'));
        Notification::assertNotSentTo($outroConsultor, RetirementFundingGap::class);
    }

    public function test_objetivo_privado_da_ana_nao_avisa_nem_aparece_para_o_bruno(): void
    {
        Notification::fake();
        $this->regraDeOrcamento();
        $this->aposentadoria(['is_private' => true], '10800.00', $this->ana);

        self::assertSame(1, app(RetirementFundingService::class)->notifyShortfalls());
        Notification::assertSentTo($this->usuarioAna, RetirementFundingGap::class);
        Notification::assertNotSentTo($this->usuarioBruno, RetirementFundingGap::class);

        $this->actingAs($this->usuarioBruno);
        app(ProfileContext::class)->set($this->perfil, $this->bruno);

        self::assertSame([], app(RetirementFundingService::class)->shortfalls());
        Livewire::test(GoalsIndex::class)->assertDontSeeHtml('data-retirement-shortfall')->assertDontSee('Aposentadoria');
    }

    public function test_a_rotina_devolve_o_contexto_que_havia_antes(): void
    {
        Notification::fake();
        $this->regraDeOrcamento();
        $this->aposentadoria();

        app(RetirementFundingService::class)->notifyShortfalls();

        self::assertSame($this->perfil->id, app(ProfileContext::class)->profileId());
        self::assertSame($this->ana->id, app(ProfileContext::class)->memberId());
        self::assertFalse(app(ProfileContext::class)->isConsultant());
    }

    public function test_a_rotina_esta_agendada_sem_subprocesso(): void
    {
        $evento = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'aposentadoria-aporte');

        self::assertNotNull($evento);
        self::assertSame('35 8 * * *', $evento->expression);
        self::assertStringNotContainsString('artisan', (string) $evento->command, 'rotina agendada nunca abre subprocesso (Schedule::call)');
    }

    public function test_o_aviso_traz_o_texto_cifrado_e_abre_a_tela_de_objetivos(): void
    {
        $g = $this->aposentadoria();
        $aviso = new RetirementFundingGap($this->perfil->id, $g->id, 'Aposentadoria', 'texto pronto');

        self::assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeEncrypted::class, $aviso);
        self::assertSame('retirement_funding_gap', $aviso->toArray($this->usuarioAna)['kind']);
        self::assertSame($this->perfil->id, $aviso->toArray($this->usuarioAna)['profile_id']);
        self::assertContains('title', \App\Casts\SensitiveNotificationData::PROTECTED);
        self::assertContains('message', \App\Casts\SensitiveNotificationData::PROTECTED);
    }
}
