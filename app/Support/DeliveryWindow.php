<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Em que horas e-mail e push de aviso de ROTINA podem chegar. As rotinas rodam de madrugada (03:10 a 04:30) e o aviso era enviado na hora: o
 * celular apitava, ou ficava mudo, às três da manhã. Fora da janela o envio espera a abertura seguinte. O sino do app não espera: o aviso já
 * está lá quando a pessoa abrir.
 */
final class DeliveryWindow
{
    /** Quando a janela abre de novo, ou nulo se ela está aberta agora. */
    public static function opensAt(?CarbonInterface $agora = null): ?CarbonImmutable
    {
        [$abre, $fecha] = array_pad((array) config('cerne.notifications.deliver_between', ['08:00', '21:00']), 2, null);

        if ($abre === null || $fecha === null) {
            return null;
        }

        $fuso = config('app.timezone');
        $agora = CarbonImmutable::instance($agora ?? now())->setTimezone($fuso);
        $abertura = $agora->setTimeFromTimeString($abre);
        $fechamento = $agora->setTimeFromTimeString($fecha);

        return match (true) {
            $agora->lt($abertura) => $abertura,
            $agora->gte($fechamento) => $abertura->addDay(),
            default => null,
        };
    }
}
