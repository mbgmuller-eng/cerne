<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;
use App\Support\GymExerciseClassifier as C;

/**
 * A parte do corpo que um exercício trabalha, mais fina que o grupo muscular guardado no exercício: "braços" vira bíceps e tríceps, "pernas"
 * vira quadríceps, posterior e panturrilha. É o que a pessoa marca ao montar um treino e o que a tela usa para dizer o que cada treino trabalha.
 *
 * A separação dentro de braços e pernas é pelo NOME do exercício, como no resto do treino automático (ver RuleBook).
 */
enum GymBodyPart: string
{
    use HasOptions;

    case Chest = 'chest';
    case Back = 'back';
    case Shoulders = 'shoulders';
    case Biceps = 'biceps';
    case Triceps = 'triceps';
    case Forearms = 'forearms';
    case Quads = 'quads';
    case Hamstrings = 'hamstrings';
    case Glutes = 'glutes';
    case Calves = 'calves';
    case Abs = 'abs';
    case Cardio = 'cardio';
    case Other = 'other';

    /** Palavras (sem acento) que põem um exercício de perna no posterior de coxa. */
    public const HAMSTRING_WORDS = ['flexora', 'levantamento terra', 'stiff','romeno', 'good morning', 'bom dia', 'nordic', 'leg curl', 'flexao de joelho', 'glute ham'];

    public function label(): string
    {
        return match ($this) {
            self::Chest => 'Peito',
            self::Back => 'Costas',
            self::Shoulders => 'Ombros',
            self::Biceps => 'Bíceps',
            self::Triceps => 'Tríceps',
            self::Forearms => 'Antebraço',
            self::Quads => 'Quadríceps e adutores',
            self::Hamstrings => 'Posterior de coxa',
            self::Glutes => 'Glúteos',
            self::Calves => 'Panturrilha',
            self::Abs => 'Abdômen',
            self::Cardio => 'Condicionamento',
            self::Other => 'Outro',
        };
    }

    /** O grupo muscular que o exercício guarda. */
    public function muscleGroup(): GymMuscleGroup
    {
        return match ($this) {
            self::Chest => GymMuscleGroup::Chest,
            self::Back => GymMuscleGroup::Back,
            self::Shoulders => GymMuscleGroup::Shoulders,
            self::Biceps, self::Triceps => GymMuscleGroup::Arms,
            self::Forearms => GymMuscleGroup::Forearms,
            self::Quads, self::Hamstrings, self::Calves => GymMuscleGroup::Legs,
            self::Glutes => GymMuscleGroup::Glutes,
            self::Abs => GymMuscleGroup::Core,
            self::Cardio => GymMuscleGroup::Cardio,
            self::Other => GymMuscleGroup::Other,
        };
    }

    public static function of(string $nome, GymMuscleGroup $grupo): self
    {
        $n = C::normalize($nome);

        return match ($grupo) {
            GymMuscleGroup::Chest => self::Chest,
            GymMuscleGroup::Back => self::Back,
            GymMuscleGroup::Shoulders => self::Shoulders,
            GymMuscleGroup::Arms => C::armPart($nome) === 'biceps' ? self::Biceps : self::Triceps,
            GymMuscleGroup::Forearms => self::Forearms,
            GymMuscleGroup::Glutes => self::Glutes,
            GymMuscleGroup::Core => self::Abs,
            GymMuscleGroup::Cardio => self::Cardio,
            GymMuscleGroup::Other => self::Other,
            GymMuscleGroup::Legs => match (true) {
                C::isCalf($nome) => self::Calves,
                collect(self::HAMSTRING_WORDS)->contains(fn (string $p) => str_contains($n, $p)) => self::Hamstrings,
                str_contains($n, 'abdutor') || str_contains($n, 'abducao') => self::Glutes,
                default => self::Quads,
            },
        };
    }

    /** @return list<self> as que se escolhem ao montar um treino de força */
    public static function trainable(): array
    {
        return [self::Chest, self::Back, self::Shoulders, self::Biceps, self::Triceps, self::Forearms, self::Quads, self::Hamstrings, self::Glutes, self::Calves, self::Abs];
    }

    /** @return array<string, string> */
    public static function trainableOptions(): array
    {
        return collect(self::trainable())->mapWithKeys(fn (self $p) => [$p->value => $p->label()])->all();
    }

    /**
     * O que vem marcado para cada foco de treino. É o ponto de partida: a pessoa marca e desmarca.
     *
     * @return list<string>
     */
    public static function defaultsFor(string $foco): array
    {
        return array_map(fn (self $p) => $p->value, match ($foco) {
            'upper' => [self::Chest, self::Back, self::Shoulders, self::Biceps, self::Triceps],
            'lower', 'legs' => [self::Quads, self::Hamstrings, self::Glutes, self::Calves],
            'push' => [self::Chest, self::Shoulders, self::Triceps],
            'pull' => [self::Back, self::Biceps],
            // Corpo inteiro (full, full_a, full_b, full_c).
            default => [self::Chest, self::Back, self::Shoulders, self::Biceps, self::Triceps, self::Quads, self::Glutes],
        });
    }

    /**
     * Só os valores válidos, sem repetir, na ordem em que a lista oferece.
     *
     * @param  array<int, mixed>  $valores
     * @return list<string>
     */
    public static function clean(array $valores): array
    {
        return array_values(array_filter(array_map(fn (self $p) => $p->value, self::trainable()), fn (string $v) => in_array($v, $valores, true)));
    }

    /**
     * Os nomes das partes que uma lista de exercícios trabalha, na ordem da lista de partes.
     *
     * @param  iterable<array{0: string, 1: GymMuscleGroup}>  $exercicios  [nome, grupo]
     * @return list<string>
     */
    public static function trained(iterable $exercicios): array
    {
        $feitas = [];

        foreach ($exercicios as [$nome, $grupo]) {
            $feitas[self::of($nome, $grupo)->value] = true;
        }

        return array_values(array_map(fn (self $p) => $p->label(), array_filter(self::cases(), fn (self $p) => isset($feitas[$p->value]))));
    }
}
