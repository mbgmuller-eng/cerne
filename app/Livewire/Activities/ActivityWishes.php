<?php

namespace App\Livewire\Activities;

use App\Enums\ActivityType;
use App\Enums\WishIntent;
use App\Enums\WishStart;
use App\Livewire\Activities\Concerns\ActivityScreen;
use App\Models\ActivityWish;
use App\Services\Activities\ActivityService;
use App\Services\Activities\ActivityWeekService;
use Carbon\CarbonImmutable;
use App\Services\Activities\ActivityWishService;
use App\Services\Activities\WeekPlannerService;
use App\Support\Activities\SessionGuide;
use App\Support\Forms\FormConsequence;
use DomainException;
use Illuminate\Validation\Rule;
use Livewire\Component;

/** "O que quero fazer": voltar, começar ou deixar para o futuro. Mostra onde caberia, quando chega a hora e só põe na semana a pedido. */
class ActivityWishes extends Component
{
    use ActivityScreen;

    public bool $open = false;

    public string $editingId = '';

    public string $activity = 'swimming';

    public string $customName = '';

    public string $intent = 'return';

    public string $times = '1';

    public string $minutes = '30';

    public string $weekday = '';

    public string $startWhen = 'manual';

    public string $startOn = '';

    public string $startWeeks = '4';

    public string $reason = '';

    public string $history = '';

    /** O item em que a pessoa está registrando a liberação. */
    public string $clearingId = '';

    public string $clearedBy = '';

    public string $clearedOn = '';

    public function mount(): void
    {
        $this->guardActivityScreen();
    }

    public function create(): void
    {
        $this->resetErrorBag();
        $this->reset('editingId', 'activity', 'customName', 'intent', 'times', 'minutes', 'weekday', 'startWhen', 'startOn', 'startWeeks', 'reason', 'history', 'clearingId');
        $this->open = true;
    }

    public function edit(string $id, ActivityWishService $wishes): void
    {
        $w = $wishes->find($id);
        $this->create();
        $this->editingId = $w->id;
        $this->activity = $w->activity->value;
        $this->customName = (string) $w->custom_name;
        $this->intent = $w->intent->value;
        $this->times = (string) $w->times_per_week;
        $this->minutes = (string) $w->minutes;
        $this->weekday = $w->weekday === null ? '' : (string) $w->weekday;
        $this->startWhen = $w->start_when->value;
        $this->startOn = (string) $w->start_on?->toDateString();
        $this->startWeeks = (string) ($w->start_weeks ?? 4);
        $this->reason = (string) $w->reason;
        $this->history = (string) $w->history;
    }

    public function save(ActivityWishService $wishes): void
    {
        $this->validate([
            'activity' => ['required', Rule::in(array_diff(ActivityType::values(), ['gym']))],
            'customName' => [$this->activity === 'other' ? 'required' : 'nullable', 'string', 'max:60'],
            'intent' => ['required', Rule::in(WishIntent::values())],
            'times' => ['required', 'integer', 'between:1,7'],
            'minutes' => ['required', 'integer', 'between:10,600'],
            'weekday' => ['nullable', 'integer', 'between:0,6'],
            'startWhen' => ['required', Rule::in(WishStart::values())],
            'startOn' => [$this->startWhen === 'date' ? 'required' : 'nullable', 'date'],
            'startWeeks' => [$this->startWhen === 'weeks' ? 'required' : 'nullable', 'integer', 'between:1,52'],
            'reason' => ['nullable', 'string', 'max:300'],
            'history' => ['nullable', 'string', 'max:600'],
        ], ['customName.required' => 'Diga o nome da atividade.', 'startOn.required' => 'Informe a partir de que data.'],
            ['activity' => 'atividade', 'times' => 'vezes por semana', 'minutes' => 'duração', 'weekday' => 'dia', 'startWhen' => 'quando começar', 'startWeeks' => 'semanas', 'reason' => 'motivo', 'history' => 'histórico']);

        try {
            $wishes->save([
                'activity' => $this->activity, 'custom_name' => $this->customName, 'intent' => $this->intent, 'times_per_week' => (int) $this->times,
                'minutes' => (int) $this->minutes, 'weekday' => $this->weekday === '' ? null : (int) $this->weekday, 'start_when' => $this->startWhen,
                'start_on' => $this->startOn, 'start_weeks' => (int) $this->startWeeks, 'reason' => $this->reason, 'history' => $this->history,
            ], $this->editingId ?: null);
        } catch (DomainException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->open = false;
        $this->dispatch('week-inputs-changed');
    }

    public function remove(string $id, ActivityWishService $wishes): void
    {
        $wishes->remove($id);
        $this->open = false;
        $this->dispatch('week-inputs-changed');
    }

    public function askClearance(string $id): void
    {
        $this->resetErrorBag();
        $this->reset('clearedBy');
        $this->clearedOn = now()->toDateString();
        $this->clearingId = $id;
        $this->open = false;
    }

    public function saveClearance(ActivityWishService $wishes): void
    {
        $this->validate(['clearedBy' => ['required', 'string', 'max:160'], 'clearedOn' => ['required', 'date', 'before_or_equal:today']],
            ['clearedBy.required' => 'Informe quem liberou.'], ['clearedBy' => 'quem liberou', 'clearedOn' => 'data']);

        $wishes->registerClearance($this->clearingId, $this->clearedBy, $this->clearedOn);
        $this->clearingId = '';
        $this->dispatch('week-inputs-changed');
    }

    public function start(string $id, ActivityWishService $wishes, WeekPlannerService $planner): void
    {
        $this->resetErrorBag();

        try {
            $wishes->start($id, $planner->completedWeeks());
        } catch (DomainException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->dispatch('week-inputs-changed');
    }

    public function pause(string $id, ActivityWishService $wishes): void
    {
        $wishes->pause($id);
        $this->dispatch('week-inputs-changed');
    }

    public function render(ActivityWishService $wishes, WeekPlannerService $planner)
    {
        $cumpridas = $planner->completedWeeks();
        $forca = array_values(array_map('intval', (array) app(ActivityService::class)->profile()->gym_days));
        $dias = ActivityWeekService::DAYS;
        $todas = $wishes->all();
        $aceitas = $planner->wishSessions(ActivityWeekService::weekStart(CarbonImmutable::today()));
        // A mesma conta que a semana usa: aceitas nos dias delas; as demais, uma depois da outra.
        $onde = $planner->placePending($todas->reject->isStarted()->values(), $forca, $aceitas);

        foreach ($aceitas as $s) {
            $onde[$s['wish']][] = $s['weekday'];
        }

        $lista = $todas->map(fn (ActivityWish $w) => [
            'wish' => $w,
            'status' => $w->isStarted() ? ['ready' => true, 'text' => 'Na sua semana desde '.$w->started_on->format('d/m/Y').'.'] : $wishes->readiness($w, $cumpridas),
            'fit' => array_map(fn (int $d) => mb_strtolower($dias[$d]).(in_array($d, $forca, true) ? ' (dia de academia)' : ''), $onde[$w->id] ?? []),
            'steps' => $w->activity === ActivityType::Running ? [] : SessionGuide::steps($w->activity, SessionGuide::introMinutes($w->activity, $w->minutes, 1)),
        ]);

        return view('livewire.activities.activity-wishes', [
            'lista' => $lista,
            'tipos' => array_diff_key(ActivityType::choices(), ['gym' => true]),
            'intencoes' => WishIntent::options(),
            'quandos' => WishStart::options(),
            'dias' => $dias,
            'consequencia' => $this->open ? FormConsequence::activityWish($this->startWhen, ActivityType::tryFrom($this->activity)) : [],
        ]);
    }
}
