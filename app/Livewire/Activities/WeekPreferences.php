<?php

namespace App\Livewire\Activities;

use App\Enums\GymEquipmentAccess;
use App\Enums\GymLevel;
use App\Livewire\Activities\Concerns\ActivityScreen;
use App\Services\Activities\ActivityService;
use App\Services\Activities\ActivityWeekService;
use App\Services\Activities\GymDraftService;
use App\Services\GymPlanService;
use App\Services\GymWorkoutGenerator;
use App\Support\Forms\FormConsequence;
use DomainException;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * "A minha agenda e a minha academia": os dias e o tempo de cada um, a divisão dos treinos, abdômen, aeróbico dentro do treino, nível, onde
 * treina e o que a pessoa não quer fazer. Grava no perfil de atividades e, a pedido, monta o treino com essa divisão.
 */
class WeekPreferences extends Component
{
    use ActivityScreen;

    private const DEFAULT_SPLITS = [2 => ['full', 'full'], 3 => ['upper', 'lower', 'upper'], 4 => ['upper', 'lower', 'upper', 'lower'], 5 => ['push', 'pull', 'legs', 'upper', 'lower'], 6 => ['push', 'pull', 'legs', 'push', 'pull', 'legs']];

    /** @var list<string> */
    public array $gymDays = [];

    /** @var array<int, string> */
    public array $dayMinutes = [];

    public string $workouts = '3';

    /** @var list<string> */
    public array $split = [];

    public bool $absEvery = true;

    public bool $cardio = false;

    public string $level = 'intermediate';

    public string $equipment = 'full_gym';

    /** Um exercício por linha. */
    public string $avoided = '';

    /** Há um rascunho de treino na tela (ele é gerado de novo no servidor ao salvar). */
    public bool $previewing = false;

    public int $variant = 0;

    public function mount(ActivityService $activities): void
    {
        $this->guardActivityScreen();
        $perfil = $activities->profile();
        $this->gymDays = array_map('strval', (array) $perfil->gym_days);
        $padrao = (string) ($perfil->session_minutes ?: 60);

        foreach (range(0, 6) as $d) {
            $this->dayMinutes[$d] = (string) (((array) $perfil->day_minutes)[$d] ?? $padrao);
        }

        $this->split = array_values((array) $perfil->gym_split);
        $this->workouts = (string) ($this->split !== [] ? count($this->split) : max(2, min(6, count($this->gymDays) ?: 3)));

        if ($this->split === []) {
            $this->split = self::DEFAULT_SPLITS[(int) $this->workouts];
        }

        $this->absEvery = $perfil->gym_split === null ? true : (bool) $perfil->abs_every_workout;
        $this->cardio = (bool) $perfil->cardio_in_workout;
        $this->level = $perfil->gym_level ?: 'intermediate';
        $this->equipment = $perfil->equipment ?: 'full_gym';
        $this->avoided = implode("\n", (array) $perfil->avoided_exercises);
    }

    public function updatedWorkouts(string $valor): void
    {
        $n = max(2, min(6, (int) $valor));
        $this->split = self::DEFAULT_SPLITS[$n];
        $this->previewing = false;
    }

    public function updated(string $campo): void
    {
        // Mudou uma resposta: o rascunho na tela deixa de valer.
        if ($campo !== 'workouts') {
            $this->previewing = false;
        }
    }

    public function save(ActivityService $activities): bool
    {
        $this->validate([
            'gymDays' => ['array'],
            'gymDays.*' => ['integer', 'between:0,6'],
            'dayMinutes.*' => ['required', 'integer', 'between:15,240'],
            'split' => ['array', 'max:6'],
            'split.*' => [Rule::in(array_keys(GymWorkoutGenerator::SPLIT_CHOICES))],
            'level' => ['required', Rule::in(GymLevel::values())],
            'equipment' => ['required', Rule::in(GymEquipmentAccess::values())],
            'avoided' => ['nullable', 'string', 'max:2000'],
        ], ['dayMinutes.*.between' => 'O tempo de cada dia vai de 15 a 240 minutos.'], ['level' => 'nível', 'equipment' => 'onde treina', 'avoided' => 'o que não quer fazer']);

        $perfil = $activities->profile();
        $activities->saveProfile((array) $perfil->goals, $this->gymDays, (int) $perfil->session_minutes, (bool) $perfil->consider_limitations);
        $activities->savePreferences([
            'day_minutes' => collect($this->gymDays)->mapWithKeys(fn ($d) => [(int) $d => $this->dayMinutes[(int) $d]])->all(),
            'gym_split' => $this->split, 'abs_every_workout' => $this->absEvery, 'cardio_in_workout' => $this->cardio,
            'gym_level' => $this->level, 'equipment' => $this->equipment, 'avoided_exercises' => preg_split('/\r\n|\r|\n/', $this->avoided),
        ]);

        session()->flash('prefs', 'Respostas guardadas.');
        $this->dispatch('week-inputs-changed');

        return true;
    }

    public function preview(ActivityService $activities, int $variacao = 0): void
    {
        $this->save($activities);
        $this->variant = $variacao;
        $this->previewing = true;
    }

    public function another(ActivityService $activities): void
    {
        $this->preview($activities, $this->variant + 1);
    }

    public function saveGym(GymDraftService $drafts, GymPlanService $plans): void
    {
        try {
            $plans->createPlanFromDraft($drafts->draft($this->variant));
        } catch (DomainException $e) {
            $this->addError('gym', $e->getMessage());

            return;
        }

        $this->previewing = false;
        session()->flash('prefs', 'Treino salvo como fase nova na Academia. Lá você troca qualquer exercício.');
        $this->dispatch('week-inputs-changed');
    }

    public function render(GymDraftService $drafts, GymPlanService $plans)
    {
        $rascunho = null;

        if ($this->previewing) {
            try {
                $rascunho = $drafts->draft($this->variant);
            } catch (DomainException $e) {
                $this->addError('gym', $e->getMessage());
            }
        }

        return view('livewire.activities.week-preferences', [
            'dias' => ActivityWeekService::DAYS,
            'focos' => GymWorkoutGenerator::SPLIT_CHOICES,
            'niveis' => GymLevel::options(),
            'equipamentos' => GymEquipmentAccess::options(),
            'rascunho' => $rascunho,
            'temFase' => $plans->activePlan() !== null,
            'consequencia' => FormConsequence::weekPreferences(count($this->gymDays)),
            'consequenciaTreino' => $this->previewing ? FormConsequence::weekGym($plans->activePlan() !== null) : [],
        ]);
    }
}
