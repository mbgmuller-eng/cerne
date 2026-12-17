<?php

namespace App\Services;

use App\Models\SelicRate;
use App\Support\Retirement\RetirementCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * A meta Selic do dia (série 432 do Banco Central, % ao ano), uma vez por dia (rotina `selic`). O objetivo de aposentadoria usa o
 * rendimento MENSAL equivalente (`monthlyPercent`). A meta só muda nas reuniões do Copom, então o valor calculado quase nunca oscila.
 * Se o Banco Central não responder, vale a última taxa conhecida e o `cerne:check` avisa quando ela passa de 7 dias.
 */
class SelicRateService
{
    private const SOURCE = 'bcb-432';

    /** Mais velha que isto, a taxa já não serve de resposta para "quanto é a Selic hoje". */
    public const STALE_AFTER_DAYS = 7;

    /**
     * Busca e grava a taxa do dia. Idempotente: rodar de novo no mesmo dia só atualiza a linha do dia (índice único da data).
     * Depois reaplica a taxa nova aos objetivos de aposentadoria.
     *
     * @return array{annual: string, monthly: string, goals: int}|null nulo se o Banco Central não respondeu
     */
    public function update(?CarbonImmutable $hoje = null): ?array
    {
        $hoje ??= CarbonImmutable::today();
        $anual = $this->fetch();

        if ($anual === null) {
            return null;
        }

        SelicRate::upsert(
            [['rate_date' => $hoje->toDateString(), 'annual_percent' => $anual, 'source' => self::SOURCE, 'created_at' => now(), 'updated_at' => now()]],
            ['rate_date'],
            ['annual_percent', 'source', 'updated_at'],
        );

        return [
            'annual' => $anual,
            'monthly' => RetirementCalculator::monthlyFromAnnual($anual),
            'goals' => app(RetirementGoalService::class)->refreshAll(),
        ];
    }

    /** A taxa mais recente, em % ao ano; nula se nunca houve (antes da primeira rodada). */
    public function latestAnnual(): ?string
    {
        $valor = SelicRate::query()->orderByDesc('rate_date')->value('annual_percent');

        return $valor === null ? null : (string) $valor;
    }

    /** O rendimento mensal equivalente à Selic mais recente, em % ao mês (4 casas); nulo sem taxa. */
    public function monthlyPercent(): ?string
    {
        $anual = $this->latestAnnual();

        return $anual === null ? null : RetirementCalculator::monthlyFromAnnual($anual);
    }

    /** Há taxa e a mais recente não passou de STALE_AFTER_DAYS? Para o `cerne:check`. */
    public function isFresh(?CarbonImmutable $hoje = null): bool
    {
        $hoje ??= CarbonImmutable::today();
        $data = SelicRate::query()->max('rate_date');

        return $data !== null && CarbonImmutable::parse($data)->diffInDays($hoje) <= self::STALE_AFTER_DAYS;
    }

    private function fetch(): ?string
    {
        try {
            $resposta = Http::timeout(15)->acceptJson()
                ->get('https://api.bcb.gov.br/dados/serie/bcdata.sgs.432/dados/ultimos/1', ['formato' => 'json'])->throw()->json();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        $valor = is_array($resposta) ? ($resposta[0]['valor'] ?? null) : null;

        // Uma meta Selic fora de 0,01% a 100% ao ano é resposta estragada, não taxa: melhor ficar com a de ontem.
        if (! is_numeric($valor) || (float) $valor < 0.01 || (float) $valor > 100) {
            return null;
        }

        return number_format((float) $valor, 4, '.', '');
    }
}
