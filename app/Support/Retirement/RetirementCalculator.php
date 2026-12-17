<?php

namespace App\Support\Retirement;

/**
 * A conta da aposentadoria: quanto é preciso ter investido para o rendimento, DEPOIS de tirar o imposto de renda e a margem de segurança,
 * pagar a renda líquida que a pessoa quer.
 *
 *   renda líquida desejada = custo de vida x (1 + % a mais)
 *   rendimento bruto       = renda líquida ÷ (1 − (IR + margem))
 *   montante necessário    = rendimento bruto ÷ rendimento mensal
 *
 * Tudo em bcmath (dinheiro nunca é float). Só a taxa mensal equivalente a uma taxa anual usa raiz, que o bcmath não faz: ela sai em
 * float e é arredondada para 4 casas do percentual antes de entrar na conta.
 */
final class RetirementCalculator
{
    /**
     * @param  string  $baseCost  custo de vida mensal (reais)
     * @param  string  $extraPercent  % a mais de renda sobre o custo (0 = só o custo)
     * @param  string  $monthlyRatePercent  rendimento em % ao mês (1.08 = 1,08% a.m.)
     * @param  string  $taxPercent  IR sobre o rendimento, em %
     * @param  string  $safetyPercent  margem de segurança sobre o rendimento, em %
     * @return array{base_cost: string, extra_percent: string, desired_net: string, haircut_percent: string, net_rate_percent: string, gross_needed: string, deductions: string, monthly_rate_percent: string, amount: string}|null
     *                                                                                                                                                                                                                  nulo quando não há como calcular (taxa zero, custo zero ou retenção de 100% ou mais)
     */
    public static function plan(string $baseCost, string $extraPercent, string $monthlyRatePercent, string $taxPercent, string $safetyPercent): ?array
    {
        $haircut = bcadd($taxPercent, $safetyPercent, 4);

        if (bccomp($baseCost, '0', 2) <= 0 || bccomp($monthlyRatePercent, '0', 4) <= 0 || bccomp($haircut, '100', 4) >= 0 || bccomp($extraPercent, '0', 4) < 0) {
            return null;
        }

        $fatorExtra = bcadd('1', bcdiv($extraPercent, '100', 8), 8);
        $desejada = self::round2(bcmul($baseCost, $fatorExtra, 8));

        $fatorLiquido = bcsub('1', bcdiv($haircut, '100', 8), 8);
        $bruto = self::round2(bcdiv($desejada, $fatorLiquido, 8));
        $taxa = bcdiv($monthlyRatePercent, '100', 10);

        return [
            'base_cost' => self::round2($baseCost),
            'extra_percent' => $extraPercent,
            'desired_net' => $desejada,
            'haircut_percent' => $haircut,
            'net_rate_percent' => bcmul($monthlyRatePercent, $fatorLiquido, 6),
            'gross_needed' => $bruto,
            'deductions' => bcsub($bruto, $desejada, 2),
            'monthly_rate_percent' => $monthlyRatePercent,
            'amount' => self::round2(bcdiv($bruto, $taxa, 8)),
        ];
    }

    /**
     * Taxa mensal composta equivalente a uma taxa anual, em % ao mês com 4 casas (13.75 a.a. -> "1.0795").
     * A taxa anual composta de 12 meses iguais, não anual ÷ 12: é como o rendimento realmente se acumula.
     */
    public static function monthlyFromAnnual(string $annualPercent): string
    {
        $mensal = (1 + (float) $annualPercent / 100) ** (1 / 12) - 1;

        return number_format($mensal * 100, 4, '.', '');
    }

    /**
     * Quanto guardar por mês, todo mês, para chegar ao montante na data da aposentadoria. O que já está guardado rende a mesma taxa (juros sobre
     * juros) e nada é retirado até lá; cada aporte entra no fim do mês. É a prestação que fecha a conta:
     * saldo x (1 + i)^n + aporte x ((1 + i)^n - 1) / i = montante. Se o saldo, só rendendo, já chega ao montante, o aporte é zero.
     *
     * @param  string  $target  montante necessário (reais)
     * @param  string  $current  quanto já está guardado (reais)
     * @param  string  $monthlyRatePercent  rendimento em % ao mês (1.0794); zero ou negativo = sem rendimento
     * @param  int  $months  meses até a data (1 ou mais)
     */
    public static function monthlyContribution(string $target, string $current, string $monthlyRatePercent, int $months): string
    {
        $months = max(1, $months);

        if (bccomp($monthlyRatePercent, '0', 4) <= 0) {
            $falta = bcsub($target, $current, 2);

            return bccomp($falta, '0', 2) > 0 ? self::round2(bcdiv($falta, (string) $months, 8)) : '0.00';
        }

        $taxa = bcdiv($monthlyRatePercent, '100', 10);
        $fator = bcpow(bcadd('1', $taxa, 10), (string) $months, 10);
        $saldoFuturo = bcmul($current, $fator, 8);

        if (bccomp($saldoFuturo, $target, 8) >= 0) {
            return '0.00';
        }

        return self::round2(bcdiv(bcmul(bcsub($target, $saldoFuturo, 8), $taxa, 12), bcsub($fator, '1', 10), 8));
    }

    /** Passou deste número de meses (50 anos), a conta devolve este valor em vez de uma data absurda. */
    public const TOO_LONG_MONTHS = 601;

    /**
     * Em quantos meses o saldo chega à meta guardando o aporte no fim de cada mês, com o saldo e cada aporte rendendo a taxa (juros sobre juros).
     * É a conta inversa de `monthlyContribution`, feita mês a mês em bcmath (no máximo 600 voltas) para o resultado nunca destoar da prestação.
     * Devolve `TOO_LONG_MONTHS` se passar de 50 anos (ou se nunca chega, ex.: aporte zero e sem rendimento).
     */
    public static function monthsToReach(string $target, string $current, string $contribution, string $monthlyRatePercent): int
    {
        $taxa = bccomp($monthlyRatePercent, '0', 4) > 0 ? bcdiv($monthlyRatePercent, '100', 10) : '0';
        $fator = bcadd('1', $taxa, 10);
        $saldo = $current;

        if (bccomp($saldo, $target, 2) >= 0) {
            return 0;
        }

        for ($mes = 1; $mes < self::TOO_LONG_MONTHS; $mes++) {
            $saldo = bcadd(bcmul($saldo, $fator, 10), $contribution, 10);

            if (bccomp($saldo, $target, 2) >= 0) {
                return $mes;
            }
        }

        return self::TOO_LONG_MONTHS;
    }

    /** Lê um percentual digitado ("1,08", "13.75", "25%") como string com ponto; nulo se não for número. */
    public static function parsePercent(string $texto): ?string
    {
        $limpo = str_replace([' ', '%'], '', trim($texto));

        if ($limpo === '' || preg_match('/^\d+([.,]\d{1,4})?$/', $limpo) !== 1) {
            return null;
        }

        return str_replace(',', '.', $limpo);
    }

    /** Arredonda para 2 casas (meio centavo para cima), só para valores positivos. */
    private static function round2(string $valor): string
    {
        return bcadd($valor, '0.005', 2);
    }
}
