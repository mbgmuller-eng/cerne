<?php

namespace App\Notifications\Concerns;

use App\Support\DeliveryWindow;
use Carbon\CarbonInterface;

/**
 * Aviso de ROTINA (vencimento, lembrete, resumo): e-mail e push esperam a janela de entrega (DeliveryWindow). O aviso do sino é gravado na hora.
 * Aviso que nasce de uma ação de alguém (mudança numa consulta, documento lido) não usa isto: chega na hora.
 */
trait DeliversInTheMorning
{
    public function withDelay(object $notifiable, string $channel): ?CarbonInterface
    {
        return $channel === 'database' ? null : DeliveryWindow::opensAt();
    }
}
