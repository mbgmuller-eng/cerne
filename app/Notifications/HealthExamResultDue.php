<?php

namespace App\Notifications;

use App\Models\HealthAppointment;
use App\Support\CareLinks;
use App\Notifications\Concerns\DeliversInTheMorning;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * No dia previsto para o resultado de um exame. Carrega o texto pronto: o worker da fila não tem perfil ativo.
 */
class HealthExamResultDue extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliversInTheMorning, Queueable;

    public const HEADING = 'Resultado de exame previsto para hoje';

    public function __construct(
        public string $profileId,
        public ?string $careProfileId,
        public string $appointmentId,
        public string $message,
        public string $memberName,
    ) {}

    /** @param  int  $quantos  exames do pedido com resultado previsto para hoje (zero no compromisso sem pedido) */
    public static function forAppointment(HealthAppointment $consulta, int $quantos): self
    {
        $detalhe = $quantos > 1 ? " ({$quantos} exames)" : '';

        return new self(
            $consulta->profile_id,
            CareLinks::careProfileId($consulta->profile_id),
            $consulta->id,
            "O resultado de {$consulta->title}{$detalhe} de {$consulta->member->name}, feito em {$consulta->scheduled_at->format('d/m')}, está previsto para hoje. Quando sair, guarde no Cerne.",
            $consulta->member->name,
        );
    }

    private function link(object $notifiable): string
    {
        return CareLinks::to($this->careProfileId, 'agenda', 'health.appointments.index', $this->profileId, $notifiable);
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
            ->subject(self::HEADING)
            ->markdown('mail.engagement-notice', [
                'recipientName' => $notifiable->name,
                'heading' => self::HEADING,
                'message' => $this->message,
                'url' => $this->link($notifiable),
                'buttonLabel' => 'Abrir a Agenda de Saúde',
            ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'health_exam_result_due',
            'profile_id' => $this->profileId,
            'health_appointment_id' => $this->appointmentId,
            'title' => self::HEADING,
            'message' => $this->message,
            'member_name' => $this->memberName,
        ];
    }

    public function toWebPush(object $notifiable, self $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title(self::HEADING)
            ->body($this->message)
            ->data(['url' => $this->link($notifiable)]);
    }
}
