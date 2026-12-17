<?php

namespace App\Services\Investments;

use App\Models\InvestmentRecord;
use App\Services\Market\FundPerformanceService;
use App\Services\Market\MarketIndexService;
use App\Support\Investments\InvestmentRateParser;
use App\Support\Retirement\RetirementCalculator;
use Carbon\CarbonImmutable;

/**
 * Quanto um investimento rende ao mês, para os objetivos ligados a ele projetarem (ver Goal::expectedReturn). Sempre ESTIMATIVA, bruta (antes do imposto
 * de renda), e só quando o Cerne consegue LER a origem; do contrário devolve o motivo e a conta segue sem rendimento: nunca se chuta uma taxa.
 *
 * Ordem: 1) fundo com CNPJ e histórico suficiente na CVM (o que o fundo rendeu de fato, em três cenários); 2) a "taxa contratada" digitada:
 * prefixada, % do CDI, CDI mais taxa, IPCA mais taxa.
 *
 * @phpstan-type Resolved array{central: ?string, low: ?string, high: ?string, detail: ?string, problem: ?string}
 */
class InvestmentReturnResolver
{
    public function __construct(private MarketIndexService $indices, private FundPerformanceService $fundos) {}

    /**
     * Taxas em % ao mês (central, mês ruim e mês bom; iguais quando a taxa é contratada) e um texto curto da origem ("13,5% ao ano").
     *
     * @return array{central: ?string, low: ?string, high: ?string, detail: ?string, problem: ?string}
     */
    public function resolve(InvestmentRecord $investimento, ?CarbonImmutable $hoje = null): array
    {
        $problemaDoFundo = null;

        if (filled($investimento->fund_cnpj)) {
            $analise = $this->fundos->analyze((string) $investimento->fund_cnpj, $hoje);

            if ($analise['ok'] && bccomp($analise['central'], '0', 4) > 0) {
                return [
                    'central' => $analise['central'],
                    'low' => $this->floor($analise['low']),
                    'high' => $this->floor($analise['high']),
                    'detail' => 'mediana dos '.$analise['months'].' meses de '.$this->monthText($analise['from']).' a '.$this->monthText($analise['to']).', pelo histórico de cotas da CVM',
                    'problem' => null,
                ];
            }

            $problemaDoFundo = match (true) {
                ! $analise['has_quotes'] => 'o Cerne ainda não achou cotas deste fundo na CVM (confira o CNPJ; o histórico chega até um dia depois do cadastro)',
                $analise['ok'] => 'o fundo rendeu menos que zero na mediana dos últimos meses, então não dá para projetar',
                default => 'a CVM só tem '.$analise['months'].' '.($analise['months'] === 1 ? 'mês fechado' : 'meses fechados').' de histórico do fundo, e o Cerne pede ao menos '.FundPerformanceService::MIN_RETURNS,
            };
        }

        $lida = InvestmentRateParser::parse($investimento->return_rate);

        if ($lida === null) {
            $texto = (string) $investimento->return_rate;

            return $this->problem($problemaDoFundo ?? ('o Cerne não conseguiu ler a taxa cadastrada'.($texto !== '' ? ' ("'.$texto.'")' : ', que está em branco')));
        }

        return match ($lida['kind']) {
            'prefixed' => $this->fixed($lida['annual_percent'], $lida['text']),
            'cdi' => $this->cdi($lida['cdi_percent'], null, $lida['text']),
            'cdi_plus' => $this->cdi(null, $lida['spread_percent'], $lida['text']),
            default => $this->ipca($investimento, $lida['spread_percent'], $lida['text']),
        };
    }

    /** @return array{central: string, low: string, high: string, detail: string, problem: null} */
    private function fixed(string $annual, string $text): array
    {
        $mensal = RetirementCalculator::monthlyFromAnnual($annual);

        return ['central' => $mensal, 'low' => $mensal, 'high' => $mensal, 'detail' => $text, 'problem' => null];
    }

    private function cdi(?string $percentOfCdi, ?string $spread, string $text): array
    {
        $cdi = $this->indices->latestCdiAnnual();

        if ($cdi === null) {
            return $this->problem('o Cerne ainda não tem o CDI de hoje para calcular "'.$text.'"');
        }

        $anual = $percentOfCdi !== null
            ? (float) $cdi * (float) $percentOfCdi / 100
            : ((1 + (float) $cdi / 100) * (1 + (float) $spread / 100) - 1) * 100;

        return $this->fixed(number_format($anual, 4, '.', ''), $text.', com o CDI de hoje em '.$this->pct($cdi).' ao ano');
    }

    private function ipca(InvestmentRecord $investimento, string $spread, string $text): array
    {
        $desde = $investimento->purchase_date !== null ? CarbonImmutable::parse($investimento->purchase_date) : null;
        $estimativa = $this->indices->ipcaAnnualEstimate($desde);

        if ($estimativa === null) {
            return $this->problem('o Cerne ainda não tem o IPCA para calcular "'.$text.'"');
        }

        $anual = ((1 + (float) $estimativa['annual'] / 100) * (1 + (float) $spread / 100) - 1) * 100;
        $origem = $estimativa['fallback']
            ? 'média dos últimos 12 meses'
            : 'média de '.$this->monthText($estimativa['from']).' até '.$this->monthText($estimativa['to']).', desde o início do investimento';

        return $this->fixed(number_format($anual, 4, '.', ''), $text.', com IPCA estimado em '.$this->pct($estimativa['annual']).' ao ano ('.$origem.')');
    }

    /** Mês ruim nunca é menor que zero na projeção: o conservador é "sem rendimento", não um saldo que encolhe. */
    private function floor(string $taxa): string
    {
        return bccomp($taxa, '0', 4) < 0 ? '0.0000' : $taxa;
    }

    /** @return array{central: null, low: null, high: null, detail: null, problem: string} */
    private function problem(string $motivo): array
    {
        return ['central' => null, 'low' => null, 'high' => null, 'detail' => null, 'problem' => $motivo];
    }

    private function pct(string $valor): string
    {
        return rtrim(rtrim(number_format((float) $valor, 4, ',', '.'), '0'), ',').'%';
    }

    /** "2026-11" -> "11/2026". */
    private function monthText(string $anoMes): string
    {
        return substr($anoMes, 5, 2).'/'.substr($anoMes, 0, 4);
    }
}
