<?php

namespace App\Support\Health;

use Carbon\CarbonInterface;

/**
 * Como se lê a situação do resultado de um exame JÁ FEITO: saiu, previsto para uma data, ou sem data. A mesma frase vale para o exame de um pedido
 * e para o compromisso sem pedido. Nada é gravado aqui: "chegou o dia" é calculado na hora de mostrar.
 */
final class ExamForecast
{
    private const CHIP_ESPERANDO = 'bg-saude-200/40 text-saude-800 dark:bg-saude-800/40 dark:text-saude-200';

    private const CHIP_ATENCAO = 'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-300';

    public static function label(?CarbonInterface $previsto, bool $saiu): string
    {
        return match (true) {
            $saiu => 'Resultado saiu, falta guardar',
            $previsto === null => 'Feito, sem data do resultado',
            $previsto->isToday() => 'Resultado previsto para hoje',
            $previsto->lt(today()) => 'Era para '.$previsto->format('d/m').', falta guardar',
            default => 'Resultado previsto para '.$previsto->format('d/m'),
        };
    }

    /** Já dá para guardar: a pessoa disse que saiu, ou o dia previsto chegou. */
    public static function canStore(?CarbonInterface $previsto, bool $saiu): bool
    {
        return $saiu || ($previsto !== null && $previsto->lte(today()));
    }

    public static function chip(?CarbonInterface $previsto, bool $saiu): string
    {
        return ! $saiu && $previsto !== null && $previsto->gt(today()) ? self::CHIP_ESPERANDO : self::CHIP_ATENCAO;
    }
}
