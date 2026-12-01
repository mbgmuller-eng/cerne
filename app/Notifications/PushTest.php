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
            ->data(['url' => route('my-account')]);
    }
}
