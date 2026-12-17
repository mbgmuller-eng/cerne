<?php

namespace Tests\Feature;

use App\Enums\FundingMethod;
use App\Enums\GoalReturnSource;
use App\Enums\GoalStatus;
use App\Enums\MemberRole;
use App\Livewire\Goals\GoalsIndex;
use App\Models\FinancialProfile;
use App\Models\Goal;
use App\Models\GoalRetirementRule;
use App\Models\InvestmentRecord;
use App\Models\ProfileMember;
use App\Models\User;
use App\Support\Investments\InvestmentRateParser;
use App\Support\ProfileContext;
use App\Support\Retirement\RetirementCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Rendimento esperado em QUALQUER objetivo (decisão do dono, 2026-12-17): nenhum, uma taxa informada ou a taxa do investimento ligado. A mesma conta da
 * aposentadoria vira geral: quanto guardar por mês até a data, em quanto tempo chega guardando um valor, e, sem data nem aporte, alguns prazos.
 * Hoje é 17/12/2026.
 */
class GoalExpectedReturnTest extends TestCase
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
        $this->travelTo('2026-12-17 09:00:00');

        $this->usuarioAna = User::factory()->create();
        $this->usuarioBruno = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->couple()->create(['owner_user_id' => $this->usuarioAna->id]);
        $this->ana = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->usuarioAna->id, 'role' => MemberRole::Primary, 'name' => 'Ana']);
        $this->bruno = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->usuarioBruno->id, 'role' => MemberRole::Secondary, 'name' => 'Bruno']);
        $this->como($this->usuarioAna, $this->ana);
    }

    private function como(User $usuario, ProfileMember $membro): void
    {
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($this->perfil, $membro);
    }

    private function investimento(string $nome, string $saldo, array $campos = []): InvestmentRecord
    {
        return InvestmentRecord::factory()->for($this->perfil, 'profile')->create(array_merge([
            'name' => $nome, 'current_amount' => $saldo, 'invested_amount' => $saldo, 'member_id' => $this->ana->id, 'is_private' => false,
        ], $campos));
    }

    private function objetivo(array $campos = []): Goal
    {
        return Goal::create(array_merge([
            'name' => 'Imóvel', 'priority' => 1, 'estimated_value' => '500000.00', 'current_amount' => '0.00', 'funding_method' => FundingMethod::LumpSum,
            'status' => GoalStatus::Active, 'created_by_user_id' => $this->usuarioAna->id,
        ], $campos));
    }

    private function carregado(Goal $g): Goal
    {
        return Goal::query()->withContributionTotal()->withInvestmentCount()->with('investments', 'linkedDebt', 'retirementRule')->findOrFail($g->id);
    }

    // ---- a conta

    public function test_meses_ate_chegar_conferem_com_a_prestacao(): void
    {
        $aporte = RetirementCalculator::monthlyContribution('500000.00', '0.00', '1.0000', 120);

        self::assertSame(120, RetirementCalculator::monthsToReach('500000.00', '0.00', $aporte, '1.0000'));
        // Sem rendimento é a divisão simples: 500 aportes de mil.
        self::assertSame(500, RetirementCalculator::monthsToReach('500000.00', '0.00', '1000.00', '0'));
        // Com 1% ao mês, R$ 1.000 por mês chegam em 181 meses (ln(6) / ln(1,01), para cima).
        self::assertSame(181, RetirementCalculator::monthsToReach('500000.00', '0.00', '1000.00', '1.0000'));
    }

    public function test_ja_chegou_e_nunca_chega(): void
    {
        self::assertSame(0, RetirementCalculator::monthsToReach('1000.00', '1000.00', '0.00', '1.0000'));
        self::assertSame(RetirementCalculator::TOO_LONG_MONTHS, RetirementCalculator::monthsToReach('500000.00', '0.00', '0.00', '0'));
    }

    // ---- a leitura da taxa do investimento

    #[DataProvider('taxas')]
    public function test_le_a_taxa_contratada_so_quando_nao_ha_duvida(string $texto, ?string $tipo, ?string $valor): void
    {
        $lida = InvestmentRateParser::parse($texto);

        if ($tipo === null) {
            self::assertNull($lida, $texto);

            return;
        }

        self::assertSame($tipo, $lida['kind'], $texto);
        self::assertSame($valor, $lida['annual_percent'] ?? $lida['cdi_percent'] ?? $lida['spread_percent'], $texto);
    }

    public static function taxas(): array
    {
        return [
            'prefixada ao ano' => ['13,5% a.a.', 'prefixed', '13.5000'],
            'ao mês vira anual composta' => ['0,95% a.m.', 'prefixed', '12.0149'],
            'número solto acima de 3 é ao ano' => ['12,3', 'prefixed', '12.3000'],
            'número solto pequeno é ambíguo' => ['0,9%', null, null],
            'percentual do CDI' => ['CDI 108%', 'cdi', '108.0000'],
            'CDI mais taxa' => ['CDI + 2%', 'cdi_plus', '2.0000'],
            'IPCA mais taxa' => ['IPCA + 6,2%', 'ipca_plus', '6.2000'],
            'texto sem taxa' => ['abc', null, null],
            'em branco' => ['', null, null],
            'absurdo' => ['200% a.a.', null, null],
        ];
    }

    // ---- taxa informada

    public function test_com_taxa_informada_o_aporte_necessario_cai(): void
    {
        $sem = $this->carregado($this->objetivo(['target_date' => '2030-12-17']));
        $com = $this->carregado($this->objetivo(['target_date' => '2030-12-17', 'return_source' => GoalReturnSource::Manual, 'return_monthly_rate' => '0.8']));

        // 48 meses até a data: sem rendimento é 500.000 / 48 (a divisão simples trunca os centavos, como sempre).
        self::assertSame('10416.66', $sem->monthlyNeeded());
        self::assertSame(RetirementCalculator::monthlyContribution('500000.00', '0.00', '0.8000', 48), $com->monthlyNeeded());
        self::assertTrue(bccomp($com->monthlyNeeded(), $sem->monthlyNeeded(), 2) < 0);
    }

    public function test_a_previsao_conta_o_rendimento_e_diz_de_onde_vem(): void
    {
        $g = $this->carregado($this->objetivo(['installment_amount' => '1000.00', 'return_source' => GoalReturnSource::Manual, 'return_monthly_rate' => '1']));

        self::assertSame(181, $g->forecast()['months']);
        self::assertStringContainsString('rendendo 1% ao mês, informado por você, antes do imposto', $g->forecastLine());

        $semRendimento = $this->carregado($this->objetivo(['installment_amount' => '1000.00']));
        self::assertSame(500, $semRendimento->forecast()['months']);
        self::assertStringNotContainsString('rendendo', $semRendimento->forecastLine());
    }

    public function test_diz_quanto_aumentar_para_chegar_a_tempo_com_rendimento(): void
    {
        $g = $this->carregado($this->objetivo(['installment_amount' => '1000.00', 'target_date' => '2030-12-17', 'return_source' => GoalReturnSource::Manual, 'return_monthly_rate' => '1']));
        $f = $g->forecast();

        self::assertFalse($f['on_track']);
        $preciso = RetirementCalculator::monthlyContribution('500000.00', '0.00', '1.0000', 48);
        self::assertSame(bcsub($preciso, '1000.00', 2), $f['extra_needed']);
    }

    // ---- taxa do investimento ligado

    public function test_a_taxa_vem_do_investimento_ligado_pela_media_dos_saldos(): void
    {
        $a = $this->investimento('CDB Alfa', '30000.00', ['return_rate' => '13,5% a.a.']);
        $b = $this->investimento('CDB Beta', '10000.00', ['return_rate' => '12% a.a.']);
        $g = $this->objetivo(['return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach([$a->id, $b->id]);

        $retorno = $this->carregado($g)->expectedReturn();

        $esperado = (30000 * (float) RetirementCalculator::monthlyFromAnnual('13.5') + 10000 * (float) RetirementCalculator::monthlyFromAnnual('12')) / 40000;
        self::assertEqualsWithDelta($esperado, (float) $retorno['rate'], 0.0002);
        self::assertStringContainsString('média dos 2 investimentos ligados', $retorno['text']);
    }

    public function test_investimento_em_cdi_sem_o_cdi_guardado_nao_e_chutado(): void
    {
        $a = $this->investimento('CDB Alfa', '30000.00', ['return_rate' => 'CDI 108%']);
        $g = $this->objetivo(['installment_amount' => '1000.00', 'return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($a->id);

        $g = $this->carregado($g);
        $retorno = $g->expectedReturn();

        self::assertNull($retorno['rate']);
        self::assertStringContainsString('ainda não tem o CDI de hoje', $retorno['problem']);
        // Sem taxa, a previsão segue só com o que a pessoa guarda (nada de chute).
        self::assertSame(470, $g->forecast()['months']);
    }

    public function test_investimento_sem_taxa_cadastrada_pede_a_taxa(): void
    {
        $a = $this->investimento('Fundo X', '30000.00', ['return_rate' => null]);
        $g = $this->objetivo(['return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($a->id);

        self::assertStringContainsString('está em branco', $this->carregado($g)->expectedReturn()['problem']);
    }

    public function test_investimento_escondido_do_conjuge_nao_entra_na_taxa(): void
    {
        $visivel = $this->investimento('CDB Visível', '10000.00', ['return_rate' => '12% a.a.']);
        $escondido = $this->investimento('CDB Oculto', '90000.00', ['return_rate' => '13,5% a.a.', 'is_private' => true]);
        $g = $this->objetivo(['return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach([$visivel->id, $escondido->id]);

        $this->como($this->usuarioBruno, $this->bruno);
        $retorno = $this->carregado($g)->expectedReturn();

        // O Bruno só enxerga o de 12%: a taxa do oculto não aparece no número dele, nem por média.
        self::assertEqualsWithDelta((float) RetirementCalculator::monthlyFromAnnual('12'), (float) $retorno['rate'], 0.0001);
        self::assertStringContainsString('CDB Visível', $retorno['text']);
        self::assertStringNotContainsString('Oculto', $retorno['text']);
    }

    // ---- onde não vale

    public function test_aposentadoria_e_consorcio_nao_usam_este_rendimento(): void
    {
        $aposentadoria = $this->objetivo(['return_source' => GoalReturnSource::Manual, 'return_monthly_rate' => '1', 'target_date' => '2036-12-17']);
        GoalRetirementRule::withoutProfileScope()->create([
            'goal_id' => $aposentadoria->id, 'profile_id' => $this->perfil->id, 'cost_source' => 'manual', 'manual_cost' => '10000.00', 'extra_percent' => '0',
            'rate_source' => 'manual', 'manual_monthly_rate' => '1.0800', 'monthly_rate' => '1.0800', 'tax_percent' => '15', 'safety_percent' => '10',
        ]);

        self::assertNull($this->carregado($aposentadoria)->expectedReturn());
    }

    // ---- sem data e sem aporte

    public function test_sem_data_e_sem_aporte_mostra_alguns_prazos(): void
    {
        $sem = $this->carregado($this->objetivo());
        $com = $this->carregado($this->objetivo(['return_source' => GoalReturnSource::Manual, 'return_monthly_rate' => '0.8']));

        self::assertSame([2, 3, 5, 10], array_column($sem->scenarios(), 'years'));
        self::assertSame('20833.33', $sem->scenarios()[0]['monthly']);
        self::assertSame(RetirementCalculator::monthlyContribution('500000.00', '0.00', '0.8000', 120), $com->scenarios()[3]['monthly']);
        self::assertTrue(bccomp($com->scenarios()[3]['monthly'], $sem->scenarios()[3]['monthly'], 2) < 0);
    }

    public function test_com_data_ou_com_aporte_nao_mostra_prazos(): void
    {
        self::assertSame([], $this->carregado($this->objetivo(['target_date' => '2030-12-17']))->scenarios());
        self::assertSame([], $this->carregado($this->objetivo(['installment_amount' => '1000.00']))->scenarios());
    }

    public function test_o_vencimento_do_unico_investimento_ligado_sugere_o_prazo(): void
    {
        $cdb = $this->investimento('CDB Alfa', '100000.00', ['return_rate' => '13,5% a.a.', 'maturity_date' => '2028-12-17']);
        $g = $this->objetivo(['return_source' => GoalReturnSource::Investment]);
        $g->investments()->attach($cdb->id);

        $dica = $this->carregado($g)->maturityHint();

        self::assertSame('CDB Alfa', $dica['name']);
        self::assertSame(24, $dica['months']);
        self::assertSame(RetirementCalculator::monthlyContribution('500000.00', '100000.00', $this->carregado($g)->expectedReturn()['rate'], 24), $dica['monthly']);
    }

    public function test_com_dois_vencimentos_ou_com_data_nao_sugere(): void
    {
        $a = $this->investimento('CDB Alfa', '1000.00', ['maturity_date' => '2028-12-17']);
        $b = $this->investimento('CDB Beta', '1000.00', ['maturity_date' => '2029-12-17']);
        $g = $this->objetivo();
        $g->investments()->attach([$a->id, $b->id]);

        self::assertNull($this->carregado($g)->maturityHint());

        $comData = $this->objetivo(['target_date' => '2030-12-17']);
        $comData->investments()->attach($a->id);
        self::assertNull($this->carregado($comData)->maturityHint());
    }

    // ---- o formulário

    private function formulario(array $campos = [])
    {
        $tela = Livewire::test(GoalsIndex::class)->call('openForm')
            ->set('name', 'Imóvel')->set('estimatedValue', '500000,00')->set('installmentAmount', '1000,00');

        foreach ($campos as $campo => $valor) {
            $tela->set($campo, $valor);
        }

        return $tela;
    }

    public function test_grava_a_taxa_informada(): void
    {
        $this->formulario(['returnSource' => 'manual', 'returnMonthlyRate' => '0,8'])->call('save')->assertHasNoErrors();

        $g = Goal::query()->firstOrFail();
        self::assertSame(GoalReturnSource::Manual, $g->return_source);
        self::assertSame('0.8000', (string) $g->return_monthly_rate);
    }

    public function test_recusa_taxa_vazia_ou_absurda(): void
    {
        $this->formulario(['returnSource' => 'manual', 'returnMonthlyRate' => ''])->call('save')->assertHasErrors(['returnMonthlyRate']);
        $this->formulario(['returnSource' => 'manual', 'returnMonthlyRate' => '9'])->call('save')->assertHasErrors(['returnMonthlyRate']);
        $this->formulario(['returnSource' => 'manual', 'returnMonthlyRate' => 'abc'])->call('save')->assertHasErrors(['returnMonthlyRate']);
        self::assertSame(0, Goal::query()->count());
    }

    public function test_taxa_do_investimento_exige_investimento_ligado(): void
    {
        $this->formulario(['returnSource' => 'investment'])->call('save')->assertHasErrors(['returnSource']);

        $cdb = $this->investimento('CDB Alfa', '1000.00', ['return_rate' => '13,5% a.a.']);
        $this->formulario(['returnSource' => 'investment', 'linkType' => 'investment', 'linkedInvestmentIds' => [$cdb->id]])->call('save')->assertHasNoErrors();

        self::assertSame(GoalReturnSource::Investment, Goal::query()->firstOrFail()->return_source);
    }

    public function test_tirar_a_ligacao_devolve_para_sem_rendimento(): void
    {
        $cdb = $this->investimento('CDB Alfa', '1000.00', ['return_rate' => '13,5% a.a.']);

        $this->formulario(['linkType' => 'investment', 'linkedInvestmentIds' => [$cdb->id], 'returnSource' => 'investment'])
            ->set('linkType', '')
            ->assertSet('returnSource', 'none');
    }

    public function test_o_aviso_ao_salvar_diz_o_rendimento_considerado(): void
    {
        $this->formulario(['returnSource' => 'manual', 'returnMonthlyRate' => '0,8', 'targetDate' => '2030-12-17'])
            ->assertSee('Rendimento considerado: 0,8% ao mês, informado por você, antes do imposto')
            ->assertSee('o imposto de renda não está descontado');
    }

    public function test_o_aviso_ao_salvar_mostra_os_prazos_sem_data_nem_aporte(): void
    {
        Livewire::test(GoalsIndex::class)->call('openForm')
            ->set('name', 'Imóvel')->set('estimatedValue', '500000,00')
            ->assertSee('em 2 anos, R$ 20.833,33 por mês')
            ->assertSee('em 10 anos, R$ 4.166,66 por mês');
    }

    public function test_a_lista_mostra_rendimento_prazos_e_vencimento(): void
    {
        $this->objetivo(['name' => 'Com taxa', 'installment_amount' => '1000.00', 'return_source' => GoalReturnSource::Manual, 'return_monthly_rate' => '1']);
        $this->objetivo(['name' => 'Sem nada', 'priority' => 2]);
        $cdb = $this->investimento('CDB Alfa', '100000.00', ['return_rate' => '13,5% a.a.', 'maturity_date' => '2028-12-17']);
        $this->objetivo(['name' => 'Com CDB', 'priority' => 3, 'return_source' => GoalReturnSource::Investment])->investments()->attach($cdb->id);

        Livewire::test(GoalsIndex::class)
            ->assertSeeHtml('data-goal-return')
            ->assertSee('Rendimento considerado: 1% ao mês, informado por você')
            ->assertSeeHtml('data-goal-scenarios')
            ->assertSeeHtml('data-goal-maturity')
            ->assertSee('O investimento CDB Alfa vence em 17/12/2028');
    }

    public function test_aposentadoria_grava_sem_rendimento_proprio(): void
    {
        $this->formulario(['returnSource' => 'manual', 'returnMonthlyRate' => '0,8', 'isRetirement' => true, 'targetDate' => now()->addYears(10)->toDateString(),
            'retCostSource' => 'manual', 'retManualCost' => '10800,00', 'retExtraPercent' => '30', 'retRateSource' => 'manual', 'retManualRate' => '1,08'])
            ->call('save')->assertHasNoErrors();

        $g = Goal::query()->firstOrFail();
        self::assertSame(GoalReturnSource::None, $g->return_source);
        self::assertNull($g->return_monthly_rate);
    }
}
