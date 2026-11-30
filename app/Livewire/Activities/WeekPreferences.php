<?php

namespace App\Livewire\Activities;

use App\Enums\GymBodyPart;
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

    /** @var list<list<string>> as partes do corpo de cada treino */
    public array $parts = [];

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
        $guardadas = array_values((array) $perfil->gym_parts);
        $this->parts = count($guardadas) === count($this->split) ? $guardadas : array_map(fn (string $f) => $this->defaultParts($f), $this->split);
        $this->cardio = (bool) $perfil->cardio_in_workout;
        $this->level = $perfil->gym_level ?: 'intermediate';
        $this->equipment = $perfil->equipment ?: 'full_gym';
        $this->avoided = implode("\n", (array) $perfil->avoided_exercises);
    }

    public function updatedWorkouts(string $valor): void
    {
        $n = max(2, min(6, (int) $valor));
        $this->split = self::DEFAULT_SPLITS[$n];
        $this->parts = array_map(fn (string $f) => $this->defaultParts($f), $this->split);
        $this->previewing = false;
    }

    /** Trocar o foco de um treino troca o que vem marcado nele (sem posição, a divisão inteira mudou). */
    public function updatedSplit(mixed $foco, ?string $posicao = null): void
    {
        if ($posicao === null) {
            $this->parts = array_map(fn (string $f) => $this->defaultParts($f), array_values($this->split));

            return;
        }

        $this->parts[(int) $posicao] = $this->defaultParts((string) $foco);
    }

    /** "Abdômen em todos" marca ou desmarca o abdômen em cada treino. */
    public function updatedAbsEvery(bool $todos): void
    {
        foreach ($this->parts as $i => $partes) {
            $outras = array_diff($partes, [GymBodyPart::Abs->value]);
            $this->parts[$i] = GymBodyPart::clean($todos ? [...$outras, GymBodyPart::Abs->value] : $outras);
        }
    }

    /** Marcar ou desmarcar o abdômen num treino acerta a caixa "em todos". */
    public function updatedParts(): void
    {
        $this->absEvery = $this->parts !== [] && collect($this->parts)->every(fn (array $p) => in_array(GymBodyPart::Abs->value, $p, true));
    }

    /** @return list<string> */
    private function defaultParts(string $foco): array
    {
        return GymBodyPart::clean([...GymBodyPart::defaultsFor($foco), ...($this->absEvery ? [GymBodyPart::Abs->value] : [])]);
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
            'parts' => ['array', 'max:6'],
            'parts.*' => ['array', 'min:1'],
            'parts.*.*' => [Rule::in(array_keys(GymBodyPart::trainableOptions()))],
            'level' => ['required', Rule::in(GymLevel::values())],
            'equipment' => ['required', Rule::in(GymEquipmentAccess::values())],
            'avoided' => ['nullable', 'string', 'max:2000'],
        ], [
            'dayMinutes.*.between' => 'O tempo de cada dia vai de 15 a 240 minutos.',
            'parts.*.min' => 'Marque ao menos uma parte do corpo em cada treino.', 'parts.*.required' => 'Marque ao menos uma parte do corpo em cada treino.',
        ], ['level' => 'nível', 'equipment' => 'onde treina', 'avoided' => 'o que não quer fazer']);

        $perfil = $activities->profile();
        $activities->saveProfile((array) $perfil->goals, $this->gymDays, (int) $perfil->session_minutes, (bool) $perfil->consider_limitations);
        $activities->savePreferences([
            'day_minutes' => collect($this->gymDays)->mapWithKeys(fn ($d) => [(int) $d => $this->dayMinutes[(int) $d]])->all(),
            'gym_split' => $this->split, 'gym_parts' => $this->parts, 'abs_every_workout' => $this->absEvery, 'cardio_in_workout' => $this->cardio,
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
            'partesDoCorpo' => GymBodyPart::trainableOptions(),
            'niveis' => GymLevel::options(),
            'equipamentos' => GymEquipmentAccess::options(),
            'rascunho' => $rascunho,
            'temFase' => $plans->activePlan() !== null,
            'consequencia' => FormConsequence::weekPreferences(count($this->gymDays)),
            'consequenciaTreino' => $this->previewing ? FormConsequence::weekGym($plans->activePlan() !== null) : [],
        ]);
    }
}
