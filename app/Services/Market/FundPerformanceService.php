<?php

namespace App\Services\Market;

use App\Models\FundQuote;
use Carbon\CarbonImmutable;

/**
 * O que o histórico de cotas diz de um fundo: o retorno mensal típico (a MEDIANA, que um mês fora do normal não puxa), o de um mês ruim e o de um mês bom
 * (primeiro e terceiro quartis), sobre os últimos meses FECHADOS (o mês de hoje nunca entra). É o que o fundo rendeu, já líquido da taxa de administração
 * e antes do imposto de renda, e NÃO uma promessa do que vai render: quem mostra o número diz isso (decisão do dono, 2026-12-17).
 */
class FundPerformanceService
{
    /** Retornos mensais mínimos para falar de desempenho (decisão do dono): com menos, o histórico é curto demais. */
    public const MIN_RETURNS = 6;

    /** Quantos retornos mensais (os mais recentes) entram na conta. */
    public const WINDOW = 12;

    /**
     * @return array{ok: bool, months: int, central?: string, low?: string, high?: string, from?: string, to?: string, has_quotes: bool}
     *                                                                                                                                  `months` é quantos retornos mensais há; `has_quotes` diz se a CVM chegou a trazer alguma cota desse CNPJ.
     */
    public function analyze(string $cnpj, ?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();
        $limite = $hoje->year * 12 + $hoje->month;

        $todas = FundQuote::query()->where('fund_cnpj', $cnpj)->get(['subclass', 'ref_year', 'ref_month', 'quota']);

        if ($todas->isEmpty()) {
            return ['ok' => false, 'months' => 0, 'has_quotes' => false];
        }

        // Fundo com subclasses tem várias séries de cota: vale a que tem mais meses fechados (a sem subclasse primeiro, no empate).
        $series = $todas->filter(fn ($q) => $q->ref_year * 12 + $q->ref_month < $limite)->groupBy('subclass');
        $serie = $series->sortBy(fn ($linhas, $sub) => [-$linhas->count(), $sub === '' ? 0 : 1, $sub])->first();

        if ($serie === null) {
            return ['ok' => false, 'months' => 0, 'has_quotes' => true];
        }

        $pontos = $serie->sortBy(fn ($q) => $q->ref_year * 12 + $q->ref_month)->values()
            ->map(fn ($q) => ['idx' => $q->ref_year * 12 + $q->ref_month, 'quota' => (float) $q->quota]);

        $retornos = [];

        for ($i = 1; $i < $pontos->count(); $i++) {
            // Só meses seguidos: um buraco no histórico juntaria dois meses (ou mais) num retorno só.
            if ($pontos[$i]['idx'] - $pontos[$i - 1]['idx'] === 1 && $pontos[$i - 1]['quota'] > 0) {
                $retornos[] = ['idx' => $pontos[$i]['idx'], 'r' => ($pontos[$i]['quota'] / $pontos[$i - 1]['quota'] - 1) * 100];
            }
        }

        $retornos = array_slice($retornos, -self::WINDOW);
        $n = count($retornos);

        if ($n < self::MIN_RETURNS) {
            return ['ok' => false, 'months' => $n, 'has_quotes' => true];
        }

        $valores = array_column($retornos, 'r');
        sort($valores);

        $primeiro = $retornos[0]['idx'] - 1;
        $ultimo = $retornos[$n - 1]['idx'];

        return [
            'ok' => true,
            'months' => $n,
            'has_quotes' => true,
            'central' => $this->fmt($this->percentile($valores, 0.5)),
            // O mês ruim e o bom típicos (quartis), não o pior e o melhor da história.
            'low' => $this->fmt($this->percentile($valores, 0.25)),
            'high' => $this->fmt($this->percentile($valores, 0.75)),
            'from' => $this->month($primeiro),
            'to' => $this->month($ultimo),
        ];
    }

    /** @param list<float> $ordenados */
    private function percentile(array $ordenados, float $p): float
    {
        $posicao = (count($ordenados) - 1) * $p;
        $abaixo = (int) floor($posicao);
        $acima = (int) ceil($posicao);

        return $ordenados[$abaixo] + ($ordenados[$acima] - $ordenados[$abaixo]) * ($posicao - $abaixo);
    }

    private function fmt(float $v): string
    {
        return number_format($v, 4, '.', '');
    }

    private function month(int $idx): string
    {
        $mes = $idx % 12 === 0 ? 12 : $idx % 12;
        $ano = intdiv($idx - $mes, 12);

        return sprintf('%04d-%02d', $ano, $mes);
    }
}
