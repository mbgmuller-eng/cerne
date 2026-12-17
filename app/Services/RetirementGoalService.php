<?php

namespace App\Services;

use App\Enums\GoalStatus;
use App\Enums\Necessity;
use App\Enums\RetirementCostSource;
use App\Enums\RetirementRateSource;
use App\Models\ExpenseRecord;
use App\Models\Goal;
use App\Models\GoalRetirementRule;
use App\Support\Money;
use App\Support\Retirement\RetirementCalculator;
use Carbon\CarbonImmutable;

/**
 * O objetivo de aposentadoria: o valor dele (`goals.estimated_value`) é CALCULADO pela regra (`goal_retirement_rules`), nunca digitado.
 *
 * - Custo de vida: média dos meses FECHADOS (até 12), do total gasto ou só dos essenciais, ou um valor informado. Aporte em
 *   investimento e estorno não contam como custo.
 * - O custo médio depende do que a pessoa enxerga, e o valor do objetivo é lido pelo cônjuge também. Por isso a média é sempre a de
 *   quem pode ver o objetivo: objetivo do casal ou de uma pessoa visível ao cônjuge usa só o que NÃO foi marcado como oculto; só o
 *   objetivo privado de uma pessoa usa os lançamentos dela por inteiro. O objetivo de uma pessoa conta o que é dela mais o da família
 *   (lançamento sem dono); o do casal conta tudo o que não está oculto. Assim o total nunca entrega por subtração um gasto oculto (regra 2).
 * - A média só é refeita com a pessoa na tela (`refreshOpenGoals`, `save`): fica na regra como foto (`base_cost`). A rotina diária
 *   (`refreshAll`) só reaplica a taxa nova sobre essa foto, sem contexto de perfil.
 */
class RetirementGoalService
{
    /** Quantos meses fechados entram na média. */
    public const WINDOW_MONTHS = 12;

    public function __construct(private SelicRateService $selic) {}

    /**
     * Média mensal de gasto dos meses fechados, como o objetivo pode ver (ver a regra de privacidade acima). '0.00' sem histórico.
     *
     * @param  string|null  $memberId  dono do objetivo (nulo = a família)
     * @param  bool  $private  objetivo privado de uma pessoa
     */
    public function averageCost(RetirementCostSource $fonte, ?string $memberId, bool $private): string
    {
        if (! $fonte->isAverage()) {
            return '0.00';
        }

        $hoje = CarbonImmutable::now();

        $query = ExpenseRecord::withoutPrivacyScope()
            ->where('is_refund', false)
            ->where(fn ($q) => $q->where('year', '<', $hoje->year)
                ->orWhere(fn ($q) => $q->where('year', $hoje->year)->where('month', '<', $hoje->month)));

        $fonte === RetirementCostSource::AverageEssential
            ? $query->ofNecessity(Necessity::Essential)
            : $query->where('necessity', '!=', Necessity::Investment->value);

        if ($memberId !== null) {
            // O objetivo de uma pessoa conta o que é dela e o que é da família (sem dono): numa conta individual quase tudo é "da família".
            $query->where(fn ($q) => $q->where('member_id', $memberId)->orWhereNull('member_id'));

            if (! $private) {
                $query->where('is_private', false);
            }
        } else {
            $query->where(fn ($q) => $q->whereNull('member_id')->orWhere('is_private', false));
        }

        $porMes = $query->selectRaw('SUM(amount) as total')
            ->groupBy('year', 'month')
            ->orderByDesc('year')->orderByDesc('month')
            ->limit(self::WINDOW_MONTHS)
            ->pluck('total');

        return $porMes->isEmpty() ? '0.00' : bcdiv(Money::sum($porMes), (string) $porMes->count(), 2);
    }

    /** O rendimento mensal (% a.m.) que a regra usa: a Selic de hoje ou a taxa informada. Nulo se não houver. */
    public function monthlyRate(RetirementRateSource $fonte, ?string $manual): ?string
    {
        $taxa = $fonte === RetirementRateSource::Selic ? $this->selic->monthlyPercent() : $manual;

        return $taxa !== null && bccomp($taxa, '0', 4) > 0 ? $taxa : null;
    }

    /**
     * A conta completa para uma regra ainda não gravada (o aviso "Ao salvar" e a validação) ou já gravada.
     *
     * @return array{plan: array<string, string>, base_cost: string, rate_percent: string, annual_selic: string|null}|null nulo se faltar custo ou taxa
     */
    public function preview(RetirementCostSource $custo, ?string $manualCost, string $extraPercent, RetirementRateSource $taxa, ?string $manualRate, string $tax, string $safety, ?string $memberId, bool $private): ?array
    {
        $base = $custo === RetirementCostSource::Manual ? ($manualCost ?? '0.00') : $this->averageCost($custo, $memberId, $private);
        $rate = $this->monthlyRate($taxa, $manualRate);

        if ($rate === null) {
            return null;
        }

        $plan = RetirementCalculator::plan($base, $extraPercent, $rate, $tax, $safety);

        return $plan === null ? null : [
            'plan' => $plan,
            'base_cost' => $base,
            'rate_percent' => $rate,
            'annual_selic' => $taxa === RetirementRateSource::Selic ? $this->selic->latestAnnual() : null,
        ];
    }

    /**
     * Grava a regra do objetivo (refazendo a foto do custo) e leva o valor calculado ao objetivo. Devolve o valor, ou nulo se não deu para calcular.
     *
     * @param  array<string, mixed>  $campos  colunas de goal_retirement_rules (cost_source, manual_cost, extra_percent, rate_source, manual_monthly_rate, tax_percent, safety_percent)
     */
    public function saveRule(Goal $goal, array $campos): ?string
    {
        $regra = GoalRetirementRule::query()->where('goal_id', $goal->id)->first() ?? new GoalRetirementRule(['goal_id' => $goal->id]);
        $regra->fill($campos);

        $this->refreshBase($goal, $regra, persist: false);
        $valor = $this->applyTo($goal, $regra);
        $regra->save();

        return $valor;
    }

    /**
     * Com a pessoa na tela de objetivos: refaz o custo médio e o valor dos objetivos de aposentadoria que ela pode alterar.
     * Falha de um não derruba a tela (anotada).
     */
    public function refreshOpenGoals(): void
    {
        $objetivos = Goal::query()->active()->whereHas('retirementRule')->with('retirementRule')->get();

        foreach ($objetivos as $objetivo) {
            if (! $objetivo->isEditableByCurrentMember()) {
                continue;
            }

            try {
                $regra = $objetivo->retirementRule;
                $this->refreshBase($objetivo, $regra, persist: false);
                $this->applyTo($objetivo, $regra);

                if ($regra->isDirty()) {
                    $regra->save();
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Rotina diária: reaplica a taxa de hoje ao custo já guardado de cada objetivo ativo que usa a Selic. Sem contexto de perfil, sem consulta a lançamentos.
     *
     * @return int quantos objetivos tiveram o valor alterado
     */
    public function refreshAll(): int
    {
        $alterados = 0;

        GoalRetirementRule::withoutProfileScope()
            ->where('rate_source', RetirementRateSource::Selic->value)
            ->get()
            ->each(function (GoalRetirementRule $regra) use (&$alterados): void {
                try {
                    $objetivo = Goal::withoutGlobalScopes()->where('status', GoalStatus::Active->value)->find($regra->goal_id);

                    if ($objetivo === null) {
                        return;
                    }

                    $antes = (string) $objetivo->estimated_value;
                    $this->applyTo($objetivo, $regra);

                    if ($regra->isDirty()) {
                        $regra->save();
                    }

                    if ((string) $objetivo->fresh()->estimated_value !== $antes) {
                        $alterados++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $alterados;
    }

    /** Refaz a foto do custo de vida (só para fonte por média; o valor informado vale como está). */
    private function refreshBase(Goal $goal, GoalRetirementRule $regra, bool $persist): void
    {
        if (! $regra->cost_source->isAverage()) {
            return;
        }

        $media = $this->averageCost($regra->cost_source, $goal->member_id, (bool) $goal->is_private);

        $regra->base_cost = $media;
        $regra->base_cost_at = now();

        if ($persist && $regra->exists) {
            $regra->save();
        }
    }

    /** Calcula pela regra e grava o valor no objetivo e a taxa usada na regra (a regra só é gravada por quem chama). */
    private function applyTo(Goal $goal, GoalRetirementRule $regra): ?string
    {
        $base = $regra->cost_source === RetirementCostSource::Manual ? (string) $regra->manual_cost : (string) $regra->base_cost;
        $taxa = $this->monthlyRate($regra->rate_source, $regra->manual_monthly_rate === null ? null : (string) $regra->manual_monthly_rate);

        if ($taxa === null) {
            return null;
        }

        $plano = RetirementCalculator::plan($base, (string) $regra->extra_percent, $taxa, (string) $regra->tax_percent, (string) $regra->safety_percent);

        if ($plano === null) {
            return null;
        }

        $regra->monthly_rate = $taxa;
        $regra->computed_at = now();

        if ((string) $goal->estimated_value !== $plano['amount']) {
            $goal->update(['estimated_value' => $plano['amount']]);
        }

        return $plano['amount'];
    }
}
