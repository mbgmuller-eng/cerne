<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * "Enviar um aviso de teste": sai na hora, só por push (não vai para o sino nem para o e-mail) e não é guardado. É como a pessoa confere que o
 * aparelho está recebendo.
 */
class PushTest extends Notification
{
    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, self $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('Cerne: aviso de teste')
            ->body('Tudo certo. Este aparelho está recebendo os avisos do Cerne.')
            // Fica na tela até alguém ver, vibra e substitui o teste anterior (senão dois testes seguidos viram um só aviso no sistema).
            ->tag('cerne-teste')
            ->renotify()
            ->requireInteraction()
            ->vibrate([200, 100, 200])
            // Prioridade alta e validade curta: um teste que chega depois de uma hora não diz nada a quem está olhando a tela agora.
            ->options(['urgency' => 'high', 'TTL' => 600])
            ->data(['url' => route('my-account'), 'teste' => true]);
    }
}
