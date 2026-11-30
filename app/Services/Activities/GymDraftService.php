<?php

namespace App\Services\Activities;

use App\Enums\GymEquipmentAccess;
use App\Enums\GymGoal;
use App\Enums\GymLevel;
use App\Models\GymWorkout;
use App\Services\GymPlanService;
use App\Services\GymWorkoutGenerator;
use App\Support\GymExerciseClassifier;
use App\Support\GymGeneratorInput;
use DomainException;

/**
 * O treino montado com as respostas da pessoa: a divisão que ela escolheu, o tempo de cada dia, abdômen em todos ou não, aeróbico dentro do treino
 * ou não, o que ela não quer fazer e o que as limitações pedem para evitar. Os exercícios que ela já faz têm preferência. Mesma entrada, mesmo
 * treino: a tela só guarda o número da variação, e salvar gera de novo no servidor.
 */
class GymDraftService
{
    public function __construct(
        private readonly ActivityService $activities,
        private readonly PlanReviewService $review,
        private readonly GymPlanService $plans,
        private readonly GymWorkoutGenerator $generator,
        private readonly WeekPlannerService $planner,
    ) {}

    /**
     * Em que ordem os treinos escolhidos caem nos dias: o treino de pernas vai para um dia que não seja véspera de esporte, quando houver.
     * Devolve posições, para o foco e as partes do corpo de cada treino andarem juntos.
     *
     * @param  list<string>  $divisao
     * @return list<int>
     */
    private function order(array $divisao): array
    {
        $ordem = array_keys($divisao);
        $dias = array_values(array_map('intval', (array) $this->activities->profile()->gym_days));
        $esportes = array_keys($this->planner->sportDays());
        sort($dias);

        $pernas = collect($divisao)->search(fn (string $f) => in_array($f, ['lower', 'legs'], true));

        if ($pernas === false || $esportes === [] || count($dias) === 0) {
            return $ordem;
        }

        $boa = fn (int $posicao) => isset($dias[$posicao]) && ! in_array($dias[$posicao] + 1, $esportes, true);

        if ($boa($pernas)) {
            return $ordem;
        }

        foreach (array_keys($divisao) as $posicao) {
            if ($boa($posicao)) {
                [$ordem[$pernas], $ordem[$posicao]] = [$ordem[$posicao], $ordem[$pernas]];
                break;
            }
        }

        return $ordem;
    }

    /** @return array<string, mixed> o rascunho do treino automático, pronto para ser salvo como fase nova */
    public function draft(int $variacao = 0): array
    {
        $perfil = $this->activities->profile();
        $escolhida = array_values((array) $perfil->gym_split);

        if ($escolhida === []) {
            throw new DomainException('Escolha antes o foco de cada treino.');
        }

        $ordem = $this->order($escolhida);
        $divisao = array_map(fn (int $i) => $escolhida[$i], $ordem);
        // Sem partes guardadas (ou de uma divisão antiga), o gerador parte do que cada foco costuma trabalhar.
        $guardadas = array_values((array) $perfil->gym_parts);
        $partes = count($guardadas) === count($escolhida) ? array_map(fn (int $i) => (array) $guardadas[$i], $ordem) : [];

        $dias = array_values(array_map('intval', (array) $perfil->gym_days));
        sort($dias);
        $minutos = array_map(fn (int $i) => $this->activities->minutesFor($dias[$i] ?? ($dias[0] ?? 0)), array_keys($divisao));
        $limites = $this->review->generatorLimits();
        $fase = $this->plans->activePlan();
        // O que a pessoa já faz fica, quando cabe na divisão: assim o histórico de cargas continua.
        $atuais = $fase === null ? [] : GymWorkout::query()->where('plan_id', $fase->id)->with('workoutExercises.exercise')->get()
            ->flatMap(fn (GymWorkout $t) => $t->workoutExercises->map(fn ($i) => GymExerciseClassifier::normalize((string) $i->exercise?->name)))
            ->filter()->unique()->values()->all();
        $naoQuer = array_map(fn (string $n) => GymExerciseClassifier::normalize($n), (array) $perfil->avoided_exercises);

        $rascunho = $this->generator->generate(new GymGeneratorInput(
            $perfil->plan_goal === 'weight_loss' ? GymGoal::WeightLoss : GymGoal::GeneralHealth,
            GymLevel::tryFrom((string) $perfil->gym_level) ?? GymLevel::Intermediate,
            count($divisao),
            $minutos[0] ?? 60,
            GymEquipmentAccess::tryFrom((string) $perfil->equipment) ?? GymEquipmentAccess::FullGym,
            [],
            variant: $variacao,
            keep: $atuais,
            limitationRestrictions: $limites['restrictions'],
            avoidLoads: $limites['avoid'],
            excludeNames: array_values(array_unique([...$limites['exclude'], ...$naoQuer])),
            split: $divisao,
            workoutMinutes: $minutos,
            absEvery: (bool) $perfil->abs_every_workout,
            cardio: (bool) $perfil->cardio_in_workout,
            parts: $partes,
        ));
        $rascunho['name'] = 'Treino da minha semana ('.count($divisao).' treinos)';

        return $rascunho;
    }
}
