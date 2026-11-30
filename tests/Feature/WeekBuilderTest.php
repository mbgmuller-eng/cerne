<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\GymBodyPart;
use App\Enums\GymEquipmentAccess;
use App\Enums\GymGoal;
use App\Enums\GymLevel;
use App\Enums\GymMeasureType;
use App\Enums\GymMuscleGroup;
use App\Enums\LimitationCare;
use App\Enums\MemberRole;
use App\Enums\SubscriptionBundle;
use App\Enums\SubscriptionKind;
use App\Enums\SubscriptionStatus;
use App\Livewire\Activities\ActivityPlanPage;
use App\Livewire\Activities\ActivityWishes;
use App\Livewire\Activities\WeekPreferences;
use App\Livewire\Health\HealthFollowupIndex;
use App\Services\Activities\ReadinessService;
use App\Support\Activities\ReadinessQuestions;
use App\Livewire\Health\LimitationPanel;
use App\Models\ActivityWish;
use App\Models\FinancialProfile;
use App\Models\PhysicalLimitation;
use App\Models\ProfileMember;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Activities\ActivityService;
use App\Services\Activities\ActivityWeekService;
use App\Services\Activities\ActivityWishService;
use App\Services\Activities\LimitationService;
use App\Services\Activities\PlanReviewService;
use App\Services\Activities\RunningService;
use App\Services\Activities\WeekPlannerService;
use App\Services\GymPlanService;
use App\Services\GymWorkoutGenerator;
use App\Support\GymGeneratorInput;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Database\Seeders\GymExerciseCatalogSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Montar a semana a partir do que a pessoa quer: o local do corpo, o que ela quer fazer agora e no futuro, o tempo de cada dia e a divisão da
 * academia.
 */
class WeekBuilderTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private FinancialProfile $perfil;

    private ProfileMember $membro;

    protected function setUp(): void
    {
        parent::setUp();

        // Segunda-feira: a semana vai de 30/11 a 06/12.
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00'));

        $this->ana = User::factory()->create();
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $this->ana->id]);
        $this->membro = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->ana->id, 'role' => MemberRole::Primary]);

        Subscription::create([
            'user_id' => $this->ana->id, 'kind' => SubscriptionKind::Direct, 'bundle' => SubscriptionBundle::Completo, 'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => now()->addMonth(), 'started_at' => now(),
        ]);

        $this->actingAs($this->ana);
        app(ProfileContext::class)->set($this->perfil, $this->membro);
    }

    // --- Onde no corpo --------------------------------------------------------------------------

    public function test_o_acompanhamento_pergunta_onde_no_corpo_e_as_atividades_passam_a_cuidar(): void
    {
        $this->treino();

        Livewire::test(HealthFollowupIndex::class)->call('newFollowup')
            ->set('title', 'Dor na coxa')->set('bodyFelt', ['thigh'])->set('bodySide', 'left')->set('bodySuspected', ['lower_back', 'thigh'])
            ->assertSee('As 2 regiões informadas viram limitações')->assertSee('sugerir pausar')
            ->call('save')->assertHasNoErrors();

        $porRegiao = PhysicalLimitation::query()->get()->keyBy(fn (PhysicalLimitation $l) => $l->bodyRegion()->value);
        $this->assertSame(['lower_back', 'thigh'], $porRegiao->keys()->sort()->values()->all());
        $this->assertSame('felt', $porRegiao['thigh']->relation);
        $this->assertSame('Coxa, lado esquerdo', $porRegiao['thigh']->placeLabel());
        $this->assertSame('suspected', $porRegiao['lower_back']->relation);
        $this->assertNull($porRegiao['lower_back']->side);
        $this->assertNotNull($porRegiao['lower_back']->followup_id);
        $this->assertContains('spinal_load', $porRegiao['lower_back']->avoid);

        $this->assertNotEmpty(app(PlanReviewService::class)->suggestions()['items']);
    }

    public function test_so_observar_nao_pausa_nada_nem_segura_a_corrida(): void
    {
        $this->treino();
        app(LimitationService::class)->save($this->membro, ['region' => 'lower_back', 'status' => 'investigating', 'avoid' => ['spinal_load'], 'care' => 'watch'], $this->membro);

        $revisao = app(PlanReviewService::class);
        $this->assertEmpty($revisao->suggestions()['items']);
        $this->assertSame([], $revisao->generatorLimits()['avoid']);
        $this->assertNull(app(RunningService::class)->block());
        $this->assertSame(LimitationCare::Watch, PhysicalLimitation::query()->sole()->care);
    }

    public function test_desconforto_sem_avaliacao_com_cuidado_sugere_pausar_e_pede_cautela_com_a_corrida(): void
    {
        $this->treino();

        Livewire::test(LimitationPanel::class, ['memberId' => $this->membro->id])->call('create')
            ->set('region', 'knee')->set('status', 'self_reported')->set('side', 'both')->call('save')->assertHasNoErrors()
            ->assertSee('Sinto, sem avaliação')->assertSee('Joelho, os dois lados');

        $sugestoes = app(PlanReviewService::class)->suggestions()['items'];
        $this->assertNotEmpty($sugestoes);

        foreach ($sugestoes as $s) {
            // Sem orientação de um profissional o Cerne tira, mas não troca.
            $this->assertNotContains('swap', $s['actions']);
        }

        $this->assertStringContainsString('pediu cuidado com impacto', (string) app(RunningService::class)->block());
    }

    // --- O que quero fazer ----------------------------------------------------------------------

    public function test_atividade_que_espera_liberacao_so_entra_depois_dela_e_do_aceite(): void
    {
        $desejos = app(ActivityWishService::class);
        $natacao = $desejos->save(['activity' => 'swimming', 'intent' => 'return', 'times_per_week' => 1, 'minutes' => 45, 'start_when' => 'clearance', 'history' => 'Nadava no clube']);

        $this->assertNotSame('Nadava no clube', DB::table('activity_wishes')->value('history'));
        $this->assertSame([], app(WeekPlannerService::class)->wishSessions(CarbonImmutable::parse('2026-11-30')));

        try {
            $desejos->start($natacao->id);
            $this->fail('Entrou sem a liberação.');
        } catch (DomainException) {
        }

        $desejos->registerClearance($natacao->id, 'Dra. Teste', '2026-11-27');
        // Liberada não é aceita: só entra quando a pessoa põe.
        $this->assertSame([], app(WeekPlannerService::class)->wishSessions(CarbonImmutable::parse('2026-11-30')));

        $desejos->start($natacao->id);
        $sessoes = app(WeekPlannerService::class)->wishSessions(CarbonImmutable::parse('2026-11-30'));
        $this->assertCount(1, $sessoes);
        // Começa na dose de entrada e aumenta a cada semana, até o que a pessoa quer.
        $this->assertSame(30, $sessoes[0]['minutes']);
        $this->assertSame(45, app(WeekPlannerService::class)->wishSessions(CarbonImmutable::parse('2027-01-04'))[0]['minutes']);

        $naSemana = app(ActivityWeekService::class)->week(CarbonImmutable::parse('2026-11-30'))['items']->first(fn (array $i) => $i['type'] === ActivityType::Swimming);
        $this->assertStringStartsWith('w:'.$natacao->id, $naSemana['key']);
    }

    public function test_o_futuro_diz_quando_chega_a_hora(): void
    {
        $desejos = app(ActivityWishService::class);
        $pilates = $desejos->save(['activity' => 'pilates', 'intent' => 'future', 'times_per_week' => 1, 'minutes' => 50, 'start_when' => 'date', 'start_on' => '2027-02-01']);
        $tenis = $desejos->save(['activity' => 'tennis', 'intent' => 'future', 'times_per_week' => 1, 'minutes' => 60, 'start_when' => 'weeks', 'start_weeks' => 4]);

        $this->assertFalse($desejos->readiness($pilates)['ready']);
        $this->assertTrue($desejos->readiness($pilates, 0, CarbonImmutable::parse('2027-02-01'))['ready']);
        $this->assertFalse($desejos->readiness($tenis, 3)['ready']);
        $this->assertTrue($desejos->readiness($tenis, 4)['ready']);

        // Antes de aceitar, o Cerne já mostra onde caberia.
        $this->assertCount(1, app(WeekPlannerService::class)->placeWish($pilates, [1, 5], [0, 2, 4]));
        $this->assertNull($pilates->fresh()->started_on);
    }

    // --- A semana -------------------------------------------------------------------------------

    public function test_quem_ja_passa_de_150_com_esporte_ainda_ganha_a_atividade_que_aceitou(): void
    {
        app(ActivityService::class)->saveCommitment(['activity' => 'tennis', 'times_per_week' => 3, 'minutes' => 75, 'effort' => 7]);
        app(ActivityService::class)->saveProfile([], [0, 2, 4], 60, true);
        $natacao = app(ActivityWishService::class)->save(['activity' => 'swimming', 'intent' => 'return', 'times_per_week' => 1, 'minutes' => 30, 'start_when' => 'now']);
        app(ActivityWishService::class)->start($natacao->id);

        $proposta = app(WeekPlannerService::class)->proposal('health', [0, 1, 2, 3, 4, 5], ['walking'], false);

        $this->assertCount(1, $proposta['wish_sessions']);
        $this->assertSame(ActivityType::Swimming, $proposta['wish_sessions'][0]['type']);
        // O tênis já cobre os minutos: o plano não acrescenta aeróbico por acrescentar.
        $this->assertSame([], $proposta['week']);
    }

    public function test_quem_parte_do_zero_ganha_blocos_de_verdade_dentro_do_tempo_de_cada_dia(): void
    {
        $this->treino();
        $atividades = app(ActivityService::class);
        $atividades->saveProfile([], [0, 1, 3, 4], 60, true);
        $atividades->savePreferences(['day_minutes' => [0 => 90, 1 => 60, 3 => 90, 4 => 60]]);
        $planejador = app(WeekPlannerService::class);

        $proposta = $planejador->proposal('weight_loss', [0, 1, 2, 3, 4, 5], ['cycling', 'elliptical'], false);

        $this->assertSame(80, $proposta['planned_minutes']);
        $this->assertSame(80, array_sum(array_column($proposta['week'], 'minutes')) + $proposta['missing_minutes']);
        $this->assertSame(0, $proposta['missing_minutes']);
        $capacidades = $planejador->capacities($proposta['layout']['strength'], $proposta['layout']['aerobic']);

        foreach ($proposta['week'] as $sessao) {
            $this->assertGreaterThanOrEqual(10, $sessao['minutes']);
            $this->assertLessThanOrEqual($capacidades[$sessao['weekday']], $sessao['minutes']);
        }
    }

    // --- A academia -----------------------------------------------------------------------------

    public function test_o_treino_segue_a_divisao_escolhida_com_abdomen_em_todos_e_sem_aerobico(): void
    {
        $this->seed(GymExerciseCatalogSeeder::class);

        $rascunho = app(GymWorkoutGenerator::class)->generate(new GymGeneratorInput(
            GymGoal::GeneralHealth, GymLevel::Intermediate, 3, 60, GymEquipmentAccess::FullGym,
            split: ['upper', 'lower', 'upper'], workoutMinutes: [60, 60, 90], absEvery: true, cardio: false,
        ));

        $this->assertSame(['Parte superior', 'Parte inferior', 'Parte superior'], array_column($rascunho['workouts'], 'focus'));

        foreach ($rascunho['workouts'] as $i => $treino) {
            $grupos = array_column($treino['exercises'], 'group_value');
            $this->assertSame(2, count(array_keys($grupos, 'core', true)), $treino['name']);
            $this->assertNotContains('cardio', $grupos);
            $permitidos = $i === 1 ? ['legs', 'glutes', 'core'] : ['chest', 'back', 'shoulders', 'arms', 'core', 'forearms'];
            $this->assertSame([], array_values(array_diff($grupos, $permitidos)), $treino['name']);
        }

        // O dia de 90 minutos tem mais exercícios que o de 60.
        $this->assertGreaterThan(count($rascunho['workouts'][0]['exercises']), count($rascunho['workouts'][2]['exercises']));
    }

    // --- As telas -------------------------------------------------------------------------------

    public function test_a_lista_do_que_quero_fazer_registra_a_liberacao_e_poe_na_semana(): void
    {
        app(ActivityService::class)->saveProfile([], [0, 2, 4], 60, true);

        $tela = Livewire::test(ActivityWishes::class)->call('create')
            ->set('activity', 'swimming')->set('intent', 'return')->set('startWhen', 'clearance')->set('history', 'Nadava no clube')
            ->assertSee('Fica com o dia reservado até você registrar a liberação.')
            ->call('save')->assertHasNoErrors()->assertDispatched('week-inputs-changed')
            ->assertSee('Aguarda a liberação de um profissional.')->assertSee('Caberia em:')->assertDontSee('Pôr na semana');

        $id = ActivityWish::query()->sole()->id;
        $tela->call('askClearance', $id)->set('clearedBy', 'Dra. Teste')->call('saveClearance')->assertHasNoErrors()
            ->assertSee('Chegou a hora')->call('start', $id)->assertSee('Na sua semana desde');

        $this->assertNotNull(ActivityWish::query()->sole()->started_on);
    }

    public function test_atividade_nao_guiada_so_reserva_o_horario(): void
    {
        Livewire::test(ActivityWishes::class)->call('create')->set('activity', 'pilates')->set('intent', 'future')
            ->assertSee('o Cerne reserva o horário e acompanha duração, esforço e dor, sem montar exercícios.')
            ->call('save')->assertHasNoErrors()->assertSee('Guardada. Entra quando você pedir.')->assertSee('Quero começar agora');
    }

    public function test_a_agenda_grava_no_perfil_e_o_treino_da_divisao_vira_fase_nova(): void
    {
        $this->seed(GymExerciseCatalogSeeder::class);
        $this->treino();
        app(ActivityService::class)->saveCommitment(['activity' => 'tennis', 'weekday' => 1, 'minutes' => 75, 'effort' => 7]);

        Livewire::test(WeekPreferences::class)
            ->set('gymDays', ['0', '2', '4'])->set('workouts', '3')
            ->set('split', ['lower', 'upper', 'upper'])->set('absEvery', true)->set('cardio', false)->set('avoided', "Afundo\nBurpee")
            ->call('preview')->assertHasNoErrors()->assertDispatched('week-inputs-changed')->assertSee('Treino proposto')
            ->assertSee('A fase atual é encerrada.')
            ->call('saveGym')->assertHasNoErrors()->assertSee('Treino salvo como fase nova na Academia.');

        $perfil = app(ActivityService::class)->profile();
        $this->assertSame([0, 2, 4], $perfil->gym_days);
        $this->assertSame(['Afundo', 'Burpee'], $perfil->avoided_exercises);

        $fase = app(GymPlanService::class)->activePlan();
        $treinos = $fase->workouts()->with('workoutExercises.exercise')->orderBy('position')->get();
        $this->assertCount(3, $treinos);
        // A segunda é véspera do tênis (terça): as pernas saem dela.
        $this->assertSame('Parte superior', $treinos[0]->focus);
        $this->assertSame('Parte inferior', $treinos[1]->focus);

        foreach ($treinos as $treino) {
            $this->assertSame(2, $treino->workoutExercises->filter(fn ($i) => $i->exercise->muscle_group === GymMuscleGroup::Core)->count(), $treino->name);
            $this->assertNotContains('Afundo', $treino->workoutExercises->map(fn ($i) => $i->exercise->name)->all());
        }
    }

    public function test_as_partes_marcadas_acompanham_o_treino_quando_as_pernas_mudam_de_dia(): void
    {
        $this->seed(GymExerciseCatalogSeeder::class);
        $this->treino();
        app(ActivityService::class)->saveCommitment(['activity' => 'tennis', 'weekday' => 1, 'minutes' => 75, 'effort' => 7]);

        // Pernas no Treino A (segunda, véspera do tênis): o treino muda de dia e leva as partes dele.
        Livewire::test(WeekPreferences::class)
            ->set('gymDays', ['0', '2', '4'])->set('workouts', '3')->set('level', 'intermediate')
            ->set('split.0', 'lower')->set('split.1', 'upper')->set('split.2', 'pull')
            ->assertSet('parts.2', ['back', 'biceps', 'abs'])
            ->set('parts.0', ['quads', 'calves'])->assertSet('absEvery', false)
            ->set('parts.1', ['biceps', 'triceps', 'abs'])
            ->call('preview')->assertHasNoErrors()->assertSee('Trabalha:')
            ->call('saveGym')->assertHasNoErrors();

        $this->assertSame([['quads', 'calves'], ['biceps', 'triceps', 'abs'], ['back', 'biceps', 'abs']], app(ActivityService::class)->profile()->gym_parts);

        $trabalhadas = app(GymPlanService::class)->activePlan()->workouts()->with('workoutExercises.exercise')->orderBy('position')->get()
            ->map(fn ($t) => $t->workoutExercises->map(fn ($i) => GymBodyPart::of($i->exercise->name, $i->exercise->muscle_group)->value)->unique()->sort()->values()->all())
            ->all();

        $this->assertSame([['abs', 'biceps', 'triceps'], ['calves', 'quads'], ['abs', 'back', 'biceps']], $trabalhadas);

        // A tela reabre com o que foi marcado.
        Livewire::test(WeekPreferences::class)->assertSet('parts.0', ['quads', 'calves']);
    }

    public function test_abdomen_em_todos_marca_e_desmarca_em_cada_treino_e_treino_vazio_e_recusado(): void
    {
        Livewire::test(WeekPreferences::class)->set('workouts', '2')
            ->set('absEvery', false)->assertSet('parts.0', GymBodyPart::defaultsFor('full'))
            ->set('absEvery', true)->assertSet('parts.1', GymBodyPart::clean([...GymBodyPart::defaultsFor('full'), 'abs']))
            ->set('parts.1', [])->call('save')->assertHasErrors('parts.1');
    }

    public function test_a_semana_montada_mostra_os_exercicios_o_roteiro_e_o_dia_reservado(): void
    {
        $this->treino();
        app(ActivityService::class)->saveProfile([], [0, 2, 4], 60, true);
        app(ReadinessService::class)->save(array_fill_keys(array_keys(ReadinessQuestions::ALL), 'no'), null, null, null);
        app(ActivityWishService::class)->save(['activity' => 'swimming', 'intent' => 'return', 'times_per_week' => 1, 'minutes' => 30, 'start_when' => 'clearance']);

        Livewire::test(ActivityPlanPage::class)
            ->assertSee('O que o Cerne já sabe')->assertSee('A semana proposta')->assertSee('Academia: Treino A')->assertSee('Supino reto')
            ->assertSee('Natação: dia reservado')->assertSee('Aguarda a liberação de um profissional.')->assertSee('min em ritmo que deixa conversar');
    }

    public function test_a_lista_e_a_semana_dizem_o_mesmo_dia_para_o_que_ainda_nao_comecou(): void
    {
        $this->treino();
        $atividades = app(ActivityService::class);
        $atividades->saveProfile([], [0, 2, 4], 60, true);
        $atividades->saveCommitment(['activity' => 'tennis', 'weekday' => 1, 'minutes' => 60, 'effort' => 6]);
        app(ReadinessService::class)->save(array_fill_keys(array_keys(ReadinessQuestions::ALL), 'no'), null, null, null);
        $desejos = app(ActivityWishService::class);
        $natacao = $desejos->save(['activity' => 'swimming', 'intent' => 'return', 'times_per_week' => 1, 'minutes' => 30, 'start_when' => 'clearance']);
        $pilates = $desejos->save(['activity' => 'pilates', 'intent' => 'start', 'times_per_week' => 1, 'minutes' => 50, 'start_when' => 'now']);

        $planejador = app(WeekPlannerService::class);
        $onde = $planejador->placePending($desejos->all(), [0, 2, 4]);
        // Duas atividades esperando não reservam o mesmo dia.
        $this->assertNotSame($onde[$natacao->id], $onde[$pilates->id]);

        $proposta = $planejador->proposal('weight_loss', [0, 1, 2, 3, 4, 5, 6], ['walking'], false);
        $semana = app(\App\Services\Activities\WeekModelService::class)->days($proposta['layout']['strength'], $proposta['week'], $proposta['wish_sessions'], false);

        foreach ([[$natacao, 'Natação'], [$pilates, 'Pilates']] as [$desejo, $nome]) {
            $naSemana = array_values(array_filter(range(0, 6), fn (int $d) => collect($semana[$d])->contains('title', $nome.': dia reservado')));
            $this->assertSame($onde[$desejo->id], $naSemana, $nome);
        }

        $dias = \App\Services\Activities\ActivityWeekService::DAYS;
        Livewire::test(ActivityWishes::class)->assertSee('Caberia em: '.mb_strtolower($dias[$onde[$natacao->id][0]]));
    }

    private function treino(): void
    {
        $planos = app(GymPlanService::class);
        $fase = $planos->createPlan('Fase');

        foreach ([
            'Treino A' => [['Supino reto', GymMuscleGroup::Chest], ['Remada curvada', GymMuscleGroup::Back]],
            'Treino B' => [['Agachamento livre', GymMuscleGroup::Legs], ['Afundo', GymMuscleGroup::Legs]],
        ] as $nome => $exercicios) {
            $treino = $planos->addWorkout($fase, $nome, null);

            foreach ($exercicios as [$exercicio, $grupo]) {
                $planos->addExercise($treino, $planos->findOrCreateExercise($exercicio, $grupo, GymMeasureType::LoadReps), ['target_sets' => 3, 'target_reps_min' => 10, 'target_reps_max' => 12, 'rest_seconds' => 60]);
            }
        }
    }
}
