<?php

namespace App\Services\Activities;

use App\Enums\ActivityType;
use App\Enums\GymMuscleGroup;
use App\Enums\WishStart;
use App\Models\ActivityWish;
use App\Support\Activities\RunningLadder;
use App\Support\Activities\SessionGuide;

/**
 * A semana para a tela: os sete dias, cada um com os blocos e o detalhe de cada bloco (os exercícios do treino daquele dia, o roteiro das
 * sessões). As atividades que ainda não começaram aparecem como "aguardando", no dia onde caberiam. Só monta o que já foi decidido: não grava.
 */
class WeekModelService
{
    public function __construct(
        private readonly WeekPlannerService $planner,
        private readonly PlanReviewService $review,
        private readonly ActivityService $activities,
        private readonly ActivityWishService $wishes,
        private readonly RunningService $running,
    ) {}

    /**
     * @param  list<int>  $forca  dias da academia
     * @param  list<array{weekday: int, type: ActivityType, minutes: int, finisher: bool}>  $sessoes  o aeróbico do plano
     * @param  list<array{wish: string, weekday: int, type: ActivityType, name: string, minutes: int, weeks: int}>  $desejadas
     * @return list<list<array{dot: string, title: string, meta: string, steps: list<string>, exercises: list<array{name: string, dose: string, rest: ?int, core: bool}>, note: ?string, pending: bool}>>
     */
    public function days(array $forca, array $sessoes, array $desejadas, bool $leve, int $semanasCumpridas = 0): array
    {
        $dias = array_fill(0, 7, []);
        $treinos = $this->planner->strengthByDay($forca);

        foreach ($forca as $dia) {
            $treino = $treinos[$dia] ?? null;
            $tem = $this->activities->minutesFor($dia);

            if ($treino === null) {
                $dias[$dia][] = $this->block('gym', 'Academia', 'você tem '.$tem.' min', note: 'Sem treino montado: monte um na seção da academia, abaixo, ou na aba Academia.');

                continue;
            }

            $estimativa = $this->review->estimateMinutes($treino->workoutExercises);
            $dias[$dia][] = $this->block('gym', 'Academia: '.$treino->name, 'cerca de '.$estimativa.' de '.$tem.' min',
                exercises: $treino->workoutExercises->map(fn ($i) => [
                    'name' => (string) $i->exercise?->name,
                    'dose' => $i->target_duration_seconds
                        ? $i->target_sets.' × '.$i->target_duration_seconds.' s'
                        : $i->target_sets.' × '.(collect([$i->target_reps_min, $i->target_reps_max])->filter()->unique()->implode(' a ') ?: 'repetições'),
                    'rest' => $i->rest_seconds,
                    'core' => $i->exercise?->muscle_group === GymMuscleGroup::Core,
                ])->values()->all(),
                note: $estimativa > $tem ? 'Este treino passa do tempo que você tem neste dia.' : ($treino->focus ?: null));
        }

        foreach ($this->activities->commitments() as $c) {
            if ($c->isFixed()) {
                $dias[$c->weekday][] = $this->block($c->activity->isSport() ? 'sport' : 'aer', $c->name(), $c->minutes.' min', SessionGuide::steps($c->activity, $c->minutes, leve: $leve));
            }
        }

        $corrida = $this->running->active();

        if ($corrida !== null) {
            foreach (array_values((array) $corrida->weekdays) as $dia) {
                $dias[(int) $dia][] = $this->block('aer', RunningLadder::isWalkingOnly($corrida->step) ? 'Programa de caminhada' : 'Programa de caminhada e corrida',
                    RunningLadder::minutes($corrida->step).' min', [RunningLadder::WARM_UP_MINUTES.' min andando.', RunningLadder::describe($corrida->step).'.']);
            }
        }

        foreach ($sessoes as $s) {
            $dias[$s['weekday']][] = $this->block('aer', $s['type']->label().($s['finisher'] ? ' depois do treino' : ''), $s['minutes'].' min', SessionGuide::steps($s['type'], $s['minutes'], $semanasCumpridas, $leve));
        }

        foreach ($desejadas as $s) {
            $dias[$s['weekday']][] = $this->block($s['type']->isSport() ? 'sport' : 'aer', $s['name'], $s['minutes'].' min', SessionGuide::steps($s['type'], $s['minutes'], $s['weeks'], $leve));
        }

        $esperando = $this->wishes->all()->reject->isStarted()->values();
        $onde = $this->planner->placePending($esperando, $forca, $desejadas);

        foreach ($esperando as $desejo) {
            /** @var ActivityWish $desejo */
            $situacao = $this->wishes->readiness($desejo, $semanasCumpridas);

            // "No futuro, quando eu pedir" não ocupa lugar na semana: fica na lista.
            if (! $situacao['ready'] && $desejo->start_when === WishStart::Manual) {
                continue;
            }

            foreach ($onde[$desejo->id] ?? [] as $dia) {
                $dias[$dia][] = $this->block('wait', $desejo->name().': dia reservado', $situacao['ready'] ? 'pode começar' : 'aguardando', note: $situacao['text'], pending: true);
            }
        }

        return $dias;
    }

    /**
     * @param  list<string>  $steps
     * @param  list<array<string, mixed>>  $exercises
     * @return array<string, mixed>
     */
    private function block(string $dot, string $title, string $meta, array $steps = [], array $exercises = [], ?string $note = null, bool $pending = false): array
    {
        return compact('dot', 'title', 'meta', 'steps', 'exercises', 'note', 'pending');
    }
}
