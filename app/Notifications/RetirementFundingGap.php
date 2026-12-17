<?php

namespace App\Notifications;

use App\Notifications\Concerns\DeliversInTheMorning;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * O aporte que a aposentadoria pede não cabe na regra de orçamento (`RetirementFundingService::notifyShortfalls`): a pessoa e o consultor vinculado
 * são avisados a cada 7 dias até a regra ou o objetivo ser ajustado. Carrega o texto já pronto (o worker da fila não tem perfil ativo) e o nome do
 * objetivo, que vai cifrado em `notifications.data` com o resto do texto.
 */
class RetirementFundingGap extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliversInTheMorning, Queueable;

    public function __construct(
        public string $profileId,
        public string $goalId,
        public string $goalName,
        public string $message,
    ) {}

    public function title(): string
    {
        return "Aposentadoria pede ajuste na regra de orçamento: {$this->goalName}";
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable->notify_email_enabled) {
            $channels[] = 'mail';
        }

        if ($notifiable->notify_push_enabled) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->markdown('mail.engagement-notice', [
                'recipientName' => $notifiable->name,
                'heading' => 'Aposentadoria pede ajuste na regra de orçamento',
                'message' => "{$this->goalName}: {$this->message}",
                'url' => route('goals.index'),
            ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'retirement_funding_gap',
            'title' => $this->goalName,
            'message' => $this->message,
            'profile_id' => $this->profileId,
            'goal_id' => $this->goalId,
        ];
    }

    public function toWebPush(object $notifiable, self $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('Aposentadoria pede ajuste na regra de orçamento')
            ->body("{$this->goalName}: {$this->message}")
            ->data(['url' => route('goals.index')]);
    }
}
