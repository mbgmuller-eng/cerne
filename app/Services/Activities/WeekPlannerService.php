<?php

namespace App\Services\Activities;

use App\Enums\ActivityRecordStatus;
use App\Enums\ActivityType;
use App\Models\ActivityPlan;
use App\Models\ActivityRecord;
use App\Models\ActivityWish;
use App\Models\GymWorkout;
use App\Models\RunningProgram;
use App\Services\GymPlanService;
use App\Support\Activities\PlanRules;
use App\Support\Activities\RunningLadder;
use App\Support\Activities\SessionGuide;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * O planejador da semana: musculação, aeróbico e descanso, partindo do que a pessoa REALMENTE fez. Regras fixas (App\Support\Activities\
 * PlanRules), sem IA. Não grava nada: quem aplica é o ProgramUpdateService, com a aprovação da pessoa. A progressão anda pelo que foi feito,
 * e não pelo calendário: semana sem o aeróbico planejado não aumenta a seguinte.
 */
class WeekPlannerService
{
    public const GOALS = ['weight_loss' => 'Perder peso', 'health' => 'Saúde e condicionamento'];

    public function __construct(
        private readonly ActivityService $activities,
        private readonly GymPlanService $plans,
        private readonly PlanReviewService $review,
        private readonly ActivityWishService $wishes,
    ) {}

    /** Os aeróbicos que o plano sabe encaixar. Corrida tem programa próprio, com as regras dela. */
    public static function aerobicTypes(): array
    {
        return SessionGuide::guided();
    }

    /**
     * O ponto de partida: a média semanal das 4 semanas encerradas, no diário; sem diário, o que a pessoa disse que costuma fazer.
     *
     * @return array{sport: int, other: int, total: int, source: string, weeks: int}
     */
    public function baseline(?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();
        $atual = ActivityWeekService::weekStart($hoje);
        $this->activities->syncGymSessions($atual->subWeeks(4), $hoje);

        $registros = ActivityRecord::query()->where('status', ActivityRecordStatus::Done->value)
            ->whereDate('done_on', '>=', $atual->subWeeks(4)->toDateString())->whereDate('done_on', '<', $atual->toDateString())->get();

        if ($registros->isNotEmpty()) {
            // Conta só as semanas desde o primeiro registro: quem começou há duas semanas não tem a média dividida por quatro.
            $primeira = ActivityWeekService::weekStart(CarbonImmutable::parse($registros->min('done_on')));
            $semanas = max(1, (int) round($primeira->diffInDays($atual) / 7));
            $esporte = $registros->filter(fn (ActivityRecord $r) => $r->activity->isSport())->sum('minutes') / $semanas;
            $outro = $registros->filter(fn (ActivityRecord $r) => $r->activity->isAerobic() && ! $r->activity->isSport())->sum('minutes') / $semanas;

            return ['sport' => self::round5($esporte), 'other' => self::round5($outro), 'total' => self::round5($esporte) + self::round5($outro), 'source' => 'diary', 'weeks' => $semanas];
        }

        $esporte = 0;
        $outro = 0;

        foreach ($this->activities->commitments() as $c) {
            if (! $c->activity->isAerobic()) {
                continue;
            }

            $minutos = $c->minutes * ($c->isFixed() ? 1 : (int) $c->times_per_week);
            $c->activity->isSport() ? $esporte += $minutos : $outro += $minutos;
        }

        return ['sport' => self::round5($esporte), 'other' => self::round5($outro), 'total' => self::round5($esporte) + self::round5($outro), 'source' => 'profile', 'weeks' => 0];
    }

    public function target(string $objetivo, int $base, bool $leve): int
    {
        if ($leve) {
            return $base > 0 ? $base : PlanRules::LIGHT_MINUTES;
        }

        // Quem já passa do teto não aumenta.
        if ($base >= PlanRules::CEILING) {
            return $base;
        }

        $alvo = $objetivo === 'weight_loss' ? max(PlanRules::WEIGHT_LOSS_TARGET, $base + PlanRules::WEIGHT_LOSS_EXTRA) : max(PlanRules::WHO_MINIMUM, $base);

        return self::round5(min(PlanRules::CEILING, $alvo));
    }

    /** Os minutos de aeróbico do N-ésimo passo (1 = a primeira semana). */
    public function minutesAt(int $passo, int $base, int $alvo, bool $leve): int
    {
        if ($leve) {
            return $alvo;
        }

        // Quem parte de pouco ou nada começa em um volume que já faz sentido (PlanRules::START_MINUTES), e não em 15 minutos na semana.
        $atual = $alvo > $base ? max($base, min($alvo, PlanRules::START_MINUTES) - PlanRules::MAX_WEEKLY_INCREASE) : $base;
        $semana = $atual;

        for ($s = 1; $s <= $passo; $s++) {
            if ($s % PlanRules::DELOAD_EVERY === 0) {
                $semana = self::round5($atual * (100 - PlanRules::DELOAD_PERCENT) / 100);

                continue;
            }

            $atual = min($alvo, $atual + PlanRules::MAX_WEEKLY_INCREASE);
            $semana = $atual;
        }

        return $semana;
    }

    /** @return list<array{week: int, minutes: int, deload: bool}> */
    public function progression(int $base, int $alvo, bool $leve): array
    {
        return array_map(fn (int $s) => ['week' => $s, 'minutes' => $this->minutesAt($s, $base, $alvo, $leve), 'deload' => ! $leve && $s % PlanRules::DELOAD_EVERY === 0], range(1, PlanRules::WEEKS_SHOWN));
    }

    /** @return array<int, int> dia da semana => minutos de esporte com dia fixo */
    public function sportDays(): array
    {
        $dias = [];

        foreach ($this->activities->commitments() as $c) {
            if ($c->isFixed() && $c->activity->isSport()) {
                $dias[$c->weekday] = ($dias[$c->weekday] ?? 0) + $c->minutes;
            }
        }

        return $dias;
    }

    /** @return array<int, int> dia da semana => minutos do programa de caminhada e corrida em andamento (ele tem as regras dele) */
    public function runningDays(): array
    {
        $programa = RunningProgram::query()->where('is_active', true)->latest('created_at')->first();

        return $programa === null ? [] : collect((array) $programa->weekdays)->mapWithKeys(fn ($d) => [(int) $d => RunningLadder::minutes($programa->step)])->all();
    }

    /**
     * Onde entram a musculação e o aeróbico.
     *
     * Os dias da academia que a pessoa marcou no perfil VALEM como estão: o Cerne não troca, não tira o que cai em dia de esporte nem limita a
     * quantidade (no pior caso, avisa da perna na véspera). Só quem não marcou nenhum recebe uma sugestão, com os treinos de pernas fugindo da
     * véspera do esporte. O aeróbico fica nos dias disponíveis que sobram, deixando um dia sem nada quando a escolha da pessoa permite.
     *
     * @param  list<int>  $disponiveis  0 (segunda) a 6 (domingo)
     * @return array{strength: list<int>, aerobic: list<int>, leg_eve: int, from_profile: bool}
     */
    public function layout(array $disponiveis, bool $leve = false): array
    {
        $esportes = array_keys($this->sportDays());
        $corrida = array_keys($this->runningDays());
        $livres = array_values(array_diff(array_unique(array_map('intval', $disponiveis)), $esportes));
        sort($livres);

        $preferidos = array_values(array_unique(array_map('intval', (array) $this->activities->profile()->gym_days)));
        sort($preferidos);

        $fase = $this->plans->activePlan();
        $treinos = $fase !== null ? GymWorkout::query()->where('plan_id', $fase->id)->with('workoutExercises.exercise')->orderBy('position')->get() : collect();
        $primeiro = $fase !== null && $treinos->isNotEmpty() ? max(0, (int) $treinos->values()->search(fn (GymWorkout $t) => $t->id === $this->plans->nextWorkout($fase)?->id)) : 0;
        $vesperasDe = fn (array $dias): int => count(array_filter(
            array_keys($dias),
            fn (int $i) => $this->isLegWorkout($treinos[($primeiro + $i) % max(1, $treinos->count())] ?? null) && in_array($dias[$i] + 1, $esportes, true),
        ));

        if ($preferidos !== []) {
            $melhor = $preferidos;
            $vagas = max(0, 6 - count(array_unique([...$esportes, ...$corrida, ...$melhor])));
        } else {
            // Deixa um dia de descanso na semana.
            $maximoDeDias = max(0, 6 - count(array_unique([...$esportes, ...$corrida])));
            $quantos = $treinos->isEmpty() ? 0 : max(PlanRules::STRENGTH_DAYS_MIN, min(PlanRules::STRENGTH_DAYS_MAX, $treinos->count()));
            $quantos = min($quantos, count($livres), $maximoDeDias);
            $melhor = [];
            $custo = null;

            foreach (self::combinations($livres, $quantos) as $combinacao) {
                $colados = count(array_filter($combinacao, fn (int $d) => in_array($d + 1, $combinacao, true)));
                $c = $vesperasDe($combinacao) * 10 + $colados * 2;

                if ($custo === null || $c < $custo) {
                    [$melhor, $custo] = [$combinacao, $c];
                }
            }

            $vagas = max(0, $maximoDeDias - count($melhor));
        }

        // No plano leve bastam dois dias de aeróbico.
        $aerobico = array_slice(array_values(array_diff($livres, $melhor, $corrida)), 0, $leve ? min(2, $vagas) : $vagas);

        return ['strength' => $melhor, 'aerobic' => $aerobico, 'leg_eve' => $vesperasDe($melhor), 'from_profile' => $preferidos !== []];
    }

    /**
     * Quanto cabe de aeróbico em cada dia: no dia de academia, o que sobra do tempo da pessoa depois do treino daquele dia; no dia só de
     * aeróbico, o teto de uma sessão.
     *
     * @param  list<int>  $forca
     * @param  list<int>  $aerobico
     * @return array<int, int>
     */
    public function capacities(array $forca, array $aerobico): array
    {
        $treinos = $this->strengthByDay($forca);
        $saida = [];

        foreach ($forca as $dia) {
            $treino = $treinos[$dia] ?? null;
            $musculacao = $treino !== null && $treino->workoutExercises->isNotEmpty() ? $this->review->estimateMinutes($treino->workoutExercises) : PlanRules::STRENGTH_RESERVE;
            $saida[$dia] = min(PlanRules::SESSION_MAX, max(0, (int) (floor(($this->activities->minutesFor($dia) - $musculacao) / 5) * 5)));
        }

        foreach ($aerobico as $dia) {
            $saida[$dia] = PlanRules::AEROBIC_DAY_MAX;
        }

        return $saida;
    }

    /**
     * Qual treino da fase cai em cada dia de academia, na ordem do rodízio.
     *
     * @param  list<int>  $forca
     * @return array<int, GymWorkout>
     */
    public function strengthByDay(array $forca): array
    {
        $fase = $this->plans->activePlan();
        $treinos = $this->phaseWorkouts();

        if ($fase === null || $treinos->isEmpty()) {
            return [];
        }

        $primeiro = max(0, (int) $treinos->search(fn (GymWorkout $t) => $t->id === $this->plans->nextWorkout($fase)?->id));
        $saida = [];

        foreach (array_values($forca) as $i => $dia) {
            $saida[$dia] = $treinos[($primeiro + $i) % $treinos->count()];
        }

        return $saida;
    }

    /**
     * Distribui o aeróbico que falta: os dias só de aeróbico recebem a sua parte primeiro; depois os dias de academia, começando pelos de menos
     * folga; o que sobrar volta para quem ainda tem espaço. Nenhum bloco menor que PlanRules::MIN_BLOCK. No plano leve, havendo dia só de
     * aeróbico, a academia não recebe nada.
     *
     * @param  list<int>  $forca
     * @param  list<int>  $aerobico
     * @param  list<string>  $tipos
     * @param  array<int, int>  $capacidades
     * @return list<array{weekday: int, type: ActivityType, minutes: int, finisher: bool}>
     */
    public function sessions(int $falta, array $forca, array $aerobico, array $tipos, bool $leve, array $capacidades): array
    {
        $tipos = array_values(array_filter(array_map(fn (string $t) => ActivityType::tryFrom($t), $tipos), fn (?ActivityType $t) => $t !== null && SessionGuide::knows($t)))
            ?: [ActivityType::Walking];
        $comForca = $leve && $aerobico !== [] ? [] : array_values($forca);
        $dado = array_fill_keys([...$aerobico, ...$comForca], 0);
        $resto = $falta;

        foreach ($aerobico as $dia) {
            $parte = max(20, self::round5($falta * PlanRules::AEROBIC_DAY_SHARE / 100));
            $m = min($capacidades[$dia] ?? 0, $parte, $resto);

            if ($m >= PlanRules::MIN_BLOCK) {
                $dado[$dia] = $m;
                $resto -= $m;
            }
        }

        $porFolga = $comForca;
        usort($porFolga, fn (int $a, int $b) => ($capacidades[$a] ?? 0) <=> ($capacidades[$b] ?? 0));

        foreach ($porFolga as $i => $dia) {
            $parte = self::round5($resto / (count($porFolga) - $i));
            $m = min($capacidades[$dia] ?? 0, max($parte, PlanRules::MIN_BLOCK), $resto);

            if ($m >= PlanRules::MIN_BLOCK) {
                $dado[$dia] = $m;
                $resto -= $m;
            }
        }

        foreach (array_keys($dado) as $dia) {
            $extra = min($resto, ($capacidades[$dia] ?? 0) - $dado[$dia]);

            if ($extra > 0 && ($dado[$dia] > 0 || $extra >= PlanRules::MIN_BLOCK)) {
                $dado[$dia] += $extra;
                $resto -= $extra;
            }
        }

        ksort($dado);
        $saida = [];
        $i = 0;

        foreach ($dado as $dia => $m) {
            if ($m > 0) {
                $saida[] = ['weekday' => (int) $dia, 'type' => $tipos[$i++ % count($tipos)], 'minutes' => $m, 'finisher' => in_array($dia, $forca, true)];
            }
        }

        return $saida;
    }

    /**
     * Os dias que já têm dono: esporte com dia fixo, programa de corrida e as atividades já aceitas. O aeróbico do plano não conta: ele é que
     * se ajusta em volta. A lista "o que quero fazer" e a semana usam ESTA conta, para dizerem o mesmo dia.
     *
     * @param  list<array{weekday: int}>  $aceitas
     * @return list<int>
     */
    public function takenDays(array $aceitas = []): array
    {
        return array_values(array_unique([...array_keys($this->sportDays()), ...array_keys($this->runningDays()), ...array_column($aceitas, 'weekday')]));
    }

    /**
     * Onde cada atividade que ainda não começou caberia, uma depois da outra (duas não ficam reservando o mesmo dia livre).
     *
     * @param  iterable<ActivityWish>  $desejos
     * @param  list<int>  $forca
     * @param  list<array{weekday: int}>  $aceitas
     * @return array<string, list<int>> id da atividade => dias
     */
    public function placePending(iterable $desejos, array $forca, array $aceitas = []): array
    {
        $ocupados = $this->takenDays($aceitas);
        $saida = [];

        foreach ($desejos as $desejo) {
            if ($desejo->activity === ActivityType::Running) {
                continue;
            }

            $dias = $this->placeWish($desejo, $ocupados, $forca);
            $saida[$desejo->id] = $dias;
            $ocupados = array_values(array_unique([...$ocupados, ...$dias]));
        }

        return $saida;
    }

    /**
     * Em que dias uma atividade desejada caberia: o dia que a pessoa pediu; depois dias sem nada, deixando um livre; depois um dia de academia
     * que não seja de pernas; por fim, qualquer um.
     *
     * @param  list<int>  $ocupados  dias com esporte, corrida ou outra atividade aceita
     * @param  list<int>  $forca
     * @return list<int>
     */
    public function placeWish(ActivityWish $desejo, array $ocupados, array $forca): array
    {
        $treinos = $this->strengthByDay($forca);
        $livres = array_values(array_diff(range(0, 6), $ocupados, $forca));
        $semPernas = array_values(array_filter($forca, fn (int $d) => ! $this->isLegWorkout($treinos[$d] ?? null)));
        $candidatos = [
            ...($desejo->weekday !== null ? [$desejo->weekday] : []),
            // O último dia livre fica de descanso.
            ...array_slice($livres, 0, max(0, count($livres) - 1)),
            ...array_values(array_diff($semPernas, $ocupados)),
            ...array_values(array_diff(range(0, 6), $ocupados)),
            ...range(0, 6),
        ];

        $dias = array_slice(array_values(array_unique($candidatos)), 0, max(1, min(7, $desejo->times_per_week)));
        sort($dias);

        return $dias;
    }

    /**
     * As sessões das atividades que a pessoa já aceitou, em uma semana. Quem está entrando começa com a dose de entrada e aumenta a cada
     * semana.
     *
     * @return list<array{wish: string, weekday: int, type: ActivityType, name: string, minutes: int, weeks: int}>
     */
    public function wishSessions(CarbonImmutable $inicio): array
    {
        $ocupados = array_values(array_unique([...array_keys($this->sportDays()), ...array_keys($this->runningDays())]));
        $forca = $this->gymDays();
        $saida = [];

        foreach ($this->wishes->started() as $desejo) {
            /** @var ActivityWish $desejo */
            if ($desejo->activity === ActivityType::Running || ActivityWeekService::weekStart($desejo->started_on->toImmutable())->gt($inicio)) {
                continue;
            }

            $semanas = max(0, (int) round(ActivityWeekService::weekStart($desejo->started_on->toImmutable())->diffInDays($inicio) / 7));

            foreach ($this->placeWish($desejo, $ocupados, $forca) as $dia) {
                $saida[] = [
                    'wish' => $desejo->id, 'weekday' => $dia, 'type' => $desejo->activity, 'name' => $desejo->name(), 'weeks' => $semanas,
                    'minutes' => SessionGuide::introMinutes($desejo->activity, $desejo->minutes, $semanas + 1),
                ];
                $ocupados[] = $dia;
            }
        }

        return $saida;
    }

    /** @return list<int> os dias da academia do perfil */
    private function gymDays(): array
    {
        $dias = array_values(array_unique(array_map('intval', (array) $this->activities->profile()->gym_days)));
        sort($dias);

        return $dias;
    }

    /** @param  list<array{type: ActivityType, minutes: int}>  $sessoes */
    private function aerobicMinutes(array $sessoes): int
    {
        return (int) array_sum(array_map(fn (array $s) => $s['type']->isAerobic() ? $s['minutes'] : 0, $sessoes));
    }

    /** @return Collection<int, GymWorkout> */
    private function phaseWorkouts(): Collection
    {
        $fase = $this->plans->activePlan();

        return $fase !== null ? GymWorkout::query()->where('plan_id', $fase->id)->with('workoutExercises.exercise')->orderBy('position')->get() : collect();
    }

    /**
     * A proposta completa, antes de qualquer coisa ser gravada.
     *
     * @param  list<int>  $disponiveis
     * @param  list<string>  $tipos
     * @return array{goal: string, light: bool, baseline: array<string, mixed>, target: int, layout: array<string, mixed>, week: list<array<string, mixed>>, progression: list<array<string, mixed>>, sport_days: array<int, int>, running_days: array<int, int>, wish_sessions: list<array<string, mixed>>, planned_minutes: int, missing_minutes: int}
     */
    public function proposal(string $objetivo, array $disponiveis, array $tipos, bool $leve): array
    {
        $base = $this->baseline();
        $alvo = $this->target($objetivo, $base['total'], $leve);
        $divisao = $this->layout($disponiveis, $leve);
        $primeira = $this->minutesAt(1, $base['total'], $alvo, $leve);
        $corrida = $this->runningDays();
        $desejadas = $this->wishSessions(ActivityWeekService::weekStart(CarbonImmutable::today()));
        $aerobico = array_values(array_diff($divisao['aerobic'], array_column($desejadas, 'weekday')));
        $divisao['aerobic'] = $aerobico;
        $coberto = $base['sport'] + array_sum($corrida) + $this->aerobicMinutes($desejadas);
        $falta = max(0, $primeira - $coberto);
        $sessoes = $this->sessions($falta, $divisao['strength'], $aerobico, $tipos, $leve, $this->capacities($divisao['strength'], $aerobico));
        // Dia só de aeróbico que não recebeu nada não é dia de aeróbico.
        $divisao['aerobic'] = array_values(array_intersect($aerobico, array_column($sessoes, 'weekday')));
        $distribuido = (int) array_sum(array_column($sessoes, 'minutes'));

        return [
            'goal' => $objetivo,
            'light' => $leve,
            'baseline' => $base,
            'target' => $alvo,
            'layout' => $divisao,
            'week' => $sessoes,
            'progression' => $this->progression($base['total'], $alvo, $leve),
            'sport_days' => $this->sportDays(),
            'running_days' => $corrida,
            'wish_sessions' => $desejadas,
            'planned_minutes' => $primeira,
            // O que não coube no tempo dos dias marcados.
            'missing_minutes' => max(0, $falta - $distribuido),
        ];
    }

    public function active(): ?ActivityPlan
    {
        return ActivityPlan::query()->where('is_active', true)->latest('created_at')->first();
    }

    /**
     * Em que passo da progressão o plano está na semana atual: anda um a cada semana encerrada que teve ao menos 80% do aeróbico planejado.
     *
     * @return array{step: int, history: list<array{week_start: CarbonImmutable, planned: int, done: int, counted: bool}>}
     */
    public function progress(ActivityPlan $plano, ?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();
        $atual = ActivityWeekService::weekStart($hoje);
        $semana = ActivityWeekService::weekStart($plano->started_on->toImmutable());
        $passo = 1;
        $historico = [];

        for ($n = 0; $n < 104 && $semana->lt($atual); $n++, $semana = $semana->addWeek()) {
            $planejado = $this->minutesAt($passo, $plano->base_minutes, $plano->target_minutes, $plano->is_light);
            $feito = (int) $this->aerobicRecords($semana)->sum('minutes');
            $contou = $feito * 100 >= $planejado * PlanRules::ADHERENCE_PERCENT;
            $historico[] = ['week_start' => $semana, 'planned' => $planejado, 'done' => $feito, 'counted' => $contou];

            if ($contou) {
                $passo++;
            }
        }

        return ['step' => $passo, 'history' => array_reverse($historico)];
    }

    /** Quantas semanas do plano em vigor foram cumpridas (é a condição de algumas atividades desejadas). */
    public function completedWeeks(): int
    {
        $plano = $this->active();

        return $plano === null ? 0 : $this->progress($plano)['step'] - 1;
    }

    /** As sessões do plano em uma semana (a atual ou futura). Semana futura não supõe que a progressão vai andar. */
    public function sessionsFor(ActivityPlan $plano, CarbonImmutable $inicio): array
    {
        $passo = $this->progress($plano)['step'];
        $minutos = $this->minutesAt($passo, $plano->base_minutes, $plano->target_minutes, $plano->is_light);

        $corrida = $this->runningDays();
        $desejadas = $this->wishSessions($inicio);
        $forca = array_map('intval', (array) $plano->strength_days);
        $aerobico = array_values(array_diff((array) $plano->aerobic_days, array_keys($corrida), array_column($desejadas, 'weekday')));
        // Só preenche o que o esporte, a corrida e as atividades aceitas ainda não cobrem.
        $falta = max(0, $minutos - $plano->sport_minutes - array_sum($corrida) - $this->aerobicMinutes($desejadas));

        return $this->sessions($falta, $forca, $aerobico, (array) $plano->aerobic_types, $plano->is_light, $this->capacities($forca, $aerobico));
    }

    /** @return Collection<int, ActivityRecord> */
    public function aerobicRecords(CarbonImmutable $inicio): Collection
    {
        return ActivityRecord::query()->where('status', ActivityRecordStatus::Done->value)
            ->whereDate('done_on', '>=', $inicio->toDateString())->whereDate('done_on', '<=', $inicio->addDays(6)->toDateString())->get()
            ->filter(fn (ActivityRecord $r) => $r->activity->isAerobic())->values();
    }

    private function isLegWorkout(?GymWorkout $treino): bool
    {
        if ($treino === null || $treino->workoutExercises->isEmpty()) {
            return false;
        }

        return $treino->workoutExercises->filter(fn ($i) => in_array($i->exercise?->muscle_group?->value, ['legs', 'glutes'], true))->count() * 2 >= $treino->workoutExercises->count();
    }

    /**
     * @param  list<int>  $itens
     * @return list<list<int>> as combinações de $n itens, na ordem
     */
    private static function combinations(array $itens, int $n): array
    {
        if ($n <= 0) {
            return [[]];
        }

        $saida = [];

        foreach ($itens as $i => $item) {
            foreach (self::combinations(array_slice($itens, $i + 1), $n - 1) as $resto) {
                $saida[] = [$item, ...$resto];
            }
        }

        return $saida;
    }

    private static function round5(float|int $v): int
    {
        return (int) (round($v / 5) * 5);
    }
}
