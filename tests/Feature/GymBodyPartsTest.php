<?php

namespace Tests\Feature;

use App\Enums\GymBodyPart;
use App\Enums\GymMeasureType;
use App\Enums\GymMuscleGroup;
use App\Enums\SubscriptionBundle;
use App\Enums\SubscriptionKind;
use App\Enums\SubscriptionStatus;
use App\Livewire\Health\Gym\GymPlanEditor;
use App\Livewire\Health\Gym\GymPlanGenerator;
use App\Models\FinancialProfile;
use App\Models\GymExercise;
use App\Models\GymExerciseCatalog;
use App\Models\GymPlan;
use App\Models\ProfileMember;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GymPlanService;
use App\Support\ProfileContext;
use Database\Seeders\GymExerciseCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * As partes do corpo de cada treino: a pessoa marca o que quer trabalhar, nenhuma parte marcada some, e ao incluir um exercício só aparecem
 * os do grupo muscular escolhido.
 */
class GymBodyPartsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GymExerciseCatalogSeeder::class);
        $usuario = User::factory()->create();
        $perfil = FinancialProfile::factory()->create(['owner_user_id' => $usuario->id]);
        $membro = ProfileMember::factory()->create(['profile_id' => $perfil->id, 'user_id' => $usuario->id]);
        $this->actingAs($usuario);
        app(ProfileContext::class)->set($perfil, $membro);
        Subscription::create([
            'user_id' => $usuario->id, 'kind' => SubscriptionKind::Direct,
            'bundle' => SubscriptionBundle::Completo, 'status' => SubscriptionStatus::Active, 'started_at' => now(),
        ]);
    }

    /** @return list<list<string>> as partes trabalhadas em cada treino da fase ativa, pelo que foi gravado */
    private function partesGravadas(): array
    {
        $fase = app(GymPlanService::class)->activePlan();

        return $fase->workouts()->with('workoutExercises.exercise')->get()
            ->map(fn ($t) => $t->workoutExercises->map(fn ($i) => GymBodyPart::of($i->exercise->name, $i->exercise->muscle_group)->value)->unique()->values()->all())
            ->all();
    }

    public function test_o_corpo_inteiro_de_tres_dias_trabalha_biceps_e_triceps_em_todos_os_treinos(): void
    {
        Livewire::test(GymPlanGenerator::class)->call('generate')->call('save')->assertHasNoErrors();

        foreach ($this->partesGravadas() as $partes) {
            $this->assertContains('biceps', $partes);
            $this->assertContains('triceps', $partes);
            $this->assertContains('abs', $partes);
        }
    }

    public function test_superior_inferior_superior_com_abdomen_nao_perde_bracos_nem_panturrilha(): void
    {
        Livewire::test(GymPlanGenerator::class)
            ->set('level', 'intermediate')
            ->set('split.0', 'upper')->set('split.1', 'lower')->set('split.2', 'upper')
            ->call('generate')->call('save')->assertHasNoErrors();

        [$a, $b, $c] = $this->partesGravadas();

        foreach ([$a, $c] as $superior) {
            $this->assertEmpty(array_diff(['chest', 'back', 'shoulders', 'biceps', 'triceps', 'abs'], $superior));
        }

        $this->assertEmpty(array_diff(['quads', 'hamstrings', 'glutes', 'calves', 'abs'], $b));
    }

    public function test_so_o_que_foi_marcado_entra_no_treino_e_a_fase_guarda_a_escolha(): void
    {
        $tela = Livewire::test(GymPlanGenerator::class)
            ->set('days', 2)
            ->set('parts.0', ['biceps', 'triceps'])
            ->set('parts.1', ['quads', 'calves'])
            ->call('generate')
            ->assertSee('Trabalha:')
            ->call('save')->assertHasNoErrors();

        [$a, $b] = $this->partesGravadas();
        $this->assertEqualsCanonicalizing(['biceps', 'triceps'], $a);
        $this->assertEqualsCanonicalizing(['quads', 'calves'], $b);

        $fase = app(GymPlanService::class)->activePlan();
        $this->assertSame([['biceps', 'triceps'], ['quads', 'calves']], $fase->workout_layout['parts']);

        // "Os objetivos continuam": o treino novo vem com o que foi marcado.
        Livewire::test(GymPlanGenerator::class)->call('keepGoals')
            ->assertSet('parts', [['biceps', 'triceps'], ['quads', 'calves']]);
    }

    public function test_quando_as_partes_nao_cabem_no_tempo_um_unico_aviso_diz_quais_treinos(): void
    {
        $avisos = Livewire::test(GymPlanGenerator::class)->call('generate')->get('draft.warnings');

        $this->assertSame(['Treinos A, B e C: para trabalhar todas as partes marcadas, cada um fica com 8 exercícios (o usual para 60 min são 6). Desmarque uma parte se o tempo apertar.'], $avisos);
    }

    public function test_levantamento_terra_conta_como_posterior_de_coxa_e_nao_como_quadriceps(): void
    {
        $this->assertSame(GymBodyPart::Hamstrings, GymBodyPart::of('Levantamento Terra na Máquina de Alavanca', GymMuscleGroup::Legs));
        $this->assertSame(GymBodyPart::Quads, GymBodyPart::of('Leg Press 45°', GymMuscleGroup::Legs));
    }

    public function test_treino_sem_nenhuma_parte_marcada_e_recusado(): void
    {
        Livewire::test(GymPlanGenerator::class)->set('parts.1', [])->call('generate')
            ->assertHasErrors('parts.1')
            ->assertSet('draft', null);

        $this->assertSame(0, GymPlan::query()->count());
    }

    public function test_trocar_o_foco_do_treino_troca_o_que_vem_marcado(): void
    {
        Livewire::test(GymPlanGenerator::class)->set('split.0', 'pull')
            ->assertSet('parts.0', ['back', 'biceps', 'abs']);
    }

    public function test_com_esporte_a_tela_mostra_o_numero_de_treinos_que_sera_gerado(): void
    {
        Livewire::test(GymPlanGenerator::class)
            ->set('days', 5)->set('focus', 'sport')->set('sport', 'racket')->set('season', 'in_season')
            ->assertCount('split', 3)->assertCount('parts', 3)
            ->call('generate')
            ->assertHasNoErrors()
            ->assertCount('draft.workouts', 3);
    }

    public function test_ao_incluir_so_aparecem_exercicios_do_grupo_escolhido(): void
    {
        $treino = $this->treinoVazio();

        $tela = Livewire::test(GymPlanEditor::class)->call('newExercise', $treino)->set('exPart', 'biceps');
        $opcoes = $tela->viewData('opcoesDaParte');

        $this->assertNotEmpty($opcoes);

        foreach ($opcoes as $opcao) {
            $catalogo = GymExerciseCatalog::query()->findOrFail(explode(':', $opcao['key'])[1]);
            $this->assertSame(GymBodyPart::Biceps, GymBodyPart::of($catalogo->name, $catalogo->muscle_group), $catalogo->name);
        }

        // A busca também não sai do grupo.
        $this->assertSame([], $tela->set('exSearch', 'supino')->viewData('opcoesDaParte'));
        $tela->set('exPart', 'chest')->assertSet('exSearch', '')->assertSet('exGroup', 'chest');
        $this->assertNotEmpty($tela->viewData('opcoesDaParte'));
    }

    public function test_escolher_na_lista_inclui_o_exercicio_no_grupo_certo(): void
    {
        $treino = $this->treinoVazio();
        $tela = Livewire::test(GymPlanEditor::class)->call('newExercise', $treino)->set('exPart', 'triceps');
        $opcao = $tela->viewData('opcoesDaParte')[0];

        $tela->call('pickExercise', $opcao['key'])
            ->assertSet('exName', $opcao['name'])->assertSet('exGroup', 'arms')->assertSet('exPart', 'triceps')
            ->call('saveExercise')->assertHasNoErrors();

        $gravado = GymExercise::query()->where('name', $opcao['name'])->firstOrFail();
        $this->assertSame(GymMuscleGroup::Arms, $gravado->muscle_group);

        // O que já está no treino sai da lista.
        $nomes = array_column(Livewire::test(GymPlanEditor::class)->call('newExercise', $treino)->set('exPart', 'triceps')->viewData('opcoesDaParte'), 'name');
        $this->assertNotContains($opcao['name'], $nomes);
    }

    public function test_trocar_de_grupo_tira_o_escolhido_e_o_nome_digitado_fica(): void
    {
        $treino = $this->treinoVazio();
        app(GymPlanService::class)->findOrCreateExercise('Meu supino da casa', GymMuscleGroup::Chest, GymMeasureType::LoadReps);

        $tela = Livewire::test(GymPlanEditor::class)->call('newExercise', $treino);
        $meu = collect($tela->viewData('opcoesDaParte'))->firstWhere('name', 'Meu supino da casa');
        $this->assertTrue($meu['own']);

        $tela->call('pickExercise', $meu['key'])->set('exPart', 'back')->assertSet('exName', '');
        $tela->set('exName', 'Remada inventada por mim')->set('exPart', 'biceps')
            ->assertSet('exName', 'Remada inventada por mim')->assertSet('exGroup', 'arms');
    }

    public function test_o_plano_diz_o_que_cada_treino_trabalha(): void
    {
        $treino = $this->treinoVazio();
        $tela = Livewire::test(GymPlanEditor::class)->call('newExercise', $treino)->set('exPart', 'biceps');

        $tela->call('pickExercise', $tela->viewData('opcoesDaParte')[0]['key'])->call('saveExercise');

        // O "Bíceps" também está na caixa do grupo: o que vale é a linha do treino.
        preg_match('/data-trabalha>(.*?)<\/p>/su', $tela->html(), $linha);
        $this->assertSame('Trabalha: Bíceps', trim(preg_replace('/\s+/u', ' ', strip_tags($linha[1] ?? ''))));
    }

    private function treinoVazio(): string
    {
        $servico = app(GymPlanService::class);

        return $servico->addWorkout($servico->createPlan('Fase 1'), 'Treino A', null)->id;
    }
}
