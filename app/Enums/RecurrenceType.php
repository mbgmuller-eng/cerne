<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * Periodicidade de uma conta fixa ou receita recorrente.
 *
 * Compartilhado entre despesa (FixedBill) e receita (RecurringIncome) — é
 * o mesmo conceito dos dois lados do fluxo de caixa. `EveryMonths` e
 * `EveryDays` ("a cada N") só existem na conta fixa por enquanto: a receita
 * recorrente usa `basic()`.
 */
enum RecurrenceType: string
{
    use HasOptions;

    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Annual = 'annual';
    case EveryMonths = 'every_months';
    case EveryDays = 'every_days';

    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'Semanal',
            self::Monthly => 'Mensal',
            self::Annual => 'Anual',
            self::EveryMonths => 'A cada N meses',
            self::EveryDays => 'A cada N dias',
        };
    }

    /** Usa o "N" de `interval_count`. */
    public function usesInterval(): bool
    {
        return in_array($this, [self::EveryMonths, self::EveryDays], true);
    }

    /** As três que a receita recorrente conhece. @return list<self> */
    public static function basic(): array
    {
        return [self::Weekly, self::Monthly, self::Annual];
    }

    /** @return array<string, string> valor => rótulo, só das recorrências simples (receita recorrente) */
    public static function basicOptions(): array
    {
        $options = [];

        foreach (self::basic() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /** @return list<string> */
    public static function basicValues(): array
    {
        return array_map(fn (self $case) => $case->value, self::basic());
    }
}
