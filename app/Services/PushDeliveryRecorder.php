<?php

namespace App\Services;

use App\Models\PushDelivery;
use Illuminate\Notifications\Events\NotificationSending;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use NotificationChannels\WebPush\WebPushChannel;
use Throwable;

/**
 * Anota o resultado de cada envio de push (PushDelivery). O pacote de push avisa "enviou" e "falhou" por aparelho, mas sem dizer de que aviso se
 * tratava: o tipo vem do evento do Laravel que antecede o envio por este canal. Registrar nunca atrapalha o envio: qualquer falha aqui é só
 * relatada.
 */
class PushDeliveryRecorder
{
    private string $kind = 'desconhecido';

    /** @var array{sent: int, failed: int, expired: int} o que aconteceu neste processo, para o "aviso de teste" responder na hora */
    private array $tally = ['sent' => 0, 'failed' => 0, 'expired' => 0];

    public function starting(NotificationSending $evento): void
    {
        if ($evento->channel === WebPushChannel::class) {
            $this->kind = class_basename($evento->notification);
        }
    }

    public function sent(NotificationSent $evento): void
    {
        $this->record($evento->subscription->subscribable_id, PushDelivery::SENT, null);
    }

    public function failed(NotificationFailed $evento): void
    {
        $expirou = $evento->report->isSubscriptionExpired();

        $this->record(
            $evento->subscription->subscribable_id,
            $expirou ? PushDelivery::EXPIRED : PushDelivery::FAILED,
            $evento->report->getResponse()?->getStatusCode(),
        );
    }

    /** @return array{sent: int, failed: int, expired: int} */
    public function tally(): array
    {
        return $this->tally;
    }

    public function resetTally(): void
    {
        $this->tally = ['sent' => 0, 'failed' => 0, 'expired' => 0];
    }

    private function record(mixed $userId, string $status, ?int $http): void
    {
        $this->tally[$status]++;

        try {
            PushDelivery::create(['user_id' => (string) $userId, 'kind' => $this->kind, 'status' => $status, 'http_status' => $http]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
