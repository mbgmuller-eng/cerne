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
