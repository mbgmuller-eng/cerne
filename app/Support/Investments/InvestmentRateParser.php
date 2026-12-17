<?php

namespace App\Support\Investments;

use App\Support\Retirement\RetirementCalculator;

/**
 * Lê a "taxa contratada" de um investimento, que é um TEXTO LIVRE de até 50 caracteres ("CDI 108%", "IPCA + 6,2%", "13,5% a.a."), em uma taxa que a conta
 * entende. É conservador de propósito: só devolve o que reconhece sem ambiguidade e, na dúvida, devolve nulo (a tela pede a taxa à mão). Nunca chuta.
 *
 * Tipos devolvidos:
 * - `prefixed`: taxa fixa, em % ao ano (`annual_percent`); "% a.m." é convertida para o equivalente anual composto.
 * - `cdi`: % do CDI (`cdi_percent`, 108 = 108% do CDI) e `cdi_plus`: CDI mais uma taxa ao ano (`spread_percent`).
 * - `ipca_plus`: IPCA mais uma taxa ao ano (`spread_percent`).
 * Só o `prefixed` vale por si; os outros dependem de uma série do Banco Central (CDI, IPCA) e ficam reconhecidos para as próximas etapas.
 *
 * Um número solto ("13,5%", "prefixado 12,3") só vale como taxa ao ano quando é maior que 3 (uma taxa mensal de mais de 3% não existe em renda fixa);
 * abaixo disso fica ambíguo (ao mês ou ao ano?) e não se lê.
 */
final class InvestmentRateParser
{
    /** Acima disto, ao ano, o texto não é uma taxa de renda fixa e não se lê (erro de digitação, ou outra coisa). */
    private const MAX_ANNUAL = 60;

    /**
     * @return array{kind: string, annual_percent?: string, cdi_percent?: string, spread_percent?: string, text: string}|null
     */
    public static function parse(?string $texto): ?array
    {
        $t = mb_strtolower(trim((string) $texto));

        if ($t === '') {
            return null;
        }

        $t = str_replace(',', '.', $t);
        $n = '(\d+(?:\.\d+)?)';

        if (preg_match('/ipca\s*\+\s*'.$n.'/u', $t, $m) === 1) {
            return ['kind' => 'ipca_plus', 'spread_percent' => self::fmt($m[1]), 'text' => 'IPCA mais '.self::br($m[1]).'% ao ano'];
        }

        if (preg_match('/cdi\s*\+\s*'.$n.'/u', $t, $m) === 1) {
            return ['kind' => 'cdi_plus', 'spread_percent' => self::fmt($m[1]), 'text' => 'CDI mais '.self::br($m[1]).'% ao ano'];
        }

        if (preg_match('/'.$n.'\s*%\s*(?:do\s+)?cdi/u', $t, $m) === 1 || preg_match('/cdi\s*(?:de\s+)?'.$n.'\s*%?/u', $t, $m) === 1) {
            return ['kind' => 'cdi', 'cdi_percent' => self::fmt($m[1]), 'text' => self::br($m[1]).'% do CDI'];
        }

        if (preg_match('/'.$n.'\s*%\s*(a\.a\.?|ao\s+ano|a\.m\.?|ao\s+m[eê]s)/u', $t, $m) === 1) {
            $mensal = str_starts_with($m[2], 'a.m') || str_contains($m[2], 'm');
            $anual = $mensal ? self::monthlyToAnnual($m[1]) : self::fmt($m[1]);

            return self::prefixed($anual, self::br($m[1]).'% '.($mensal ? 'ao mês' : 'ao ano'));
        }

        // Número solto: só vale como taxa ao ano acima de 3 (ao mês, renda fixa não passa disso); abaixo, ao mês ou ao ano? Não se chuta.
        if (preg_match('/^(?:(?:pr[eé]-?\s*fixad[oa]|pr[eé])\s*)?'.$n.'\s*%?\s*$/u', $t, $m) === 1 && (float) $m[1] > 3) {
            return self::prefixed(self::fmt($m[1]), self::br($m[1]).'% ao ano');
        }

        return null;
    }

    /** @return array{kind: string, annual_percent: string, text: string}|null */
    private static function prefixed(string $anual, string $texto): ?array
    {
        if (bccomp($anual, '0', 4) <= 0 || bccomp($anual, (string) self::MAX_ANNUAL, 4) > 0) {
            return null;
        }

        return ['kind' => 'prefixed', 'annual_percent' => $anual, 'text' => $texto];
    }

    private static function monthlyToAnnual(string $mensal): string
    {
        return number_format(((1 + (float) $mensal / 100) ** 12 - 1) * 100, 4, '.', '');
    }

    private static function fmt(string $valor): string
    {
        return number_format((float) $valor, 4, '.', '');
    }

    private static function br(string $valor): string
    {
        return rtrim(rtrim(number_format((float) $valor, 4, ',', '.'), '0'), ',');
    }

    /** A taxa mensal equivalente a uma taxa anual, em % ao mês com 4 casas. */
    public static function monthly(string $annualPercent): string
    {
        return RetirementCalculator::monthlyFromAnnual($annualPercent);
    }
}
