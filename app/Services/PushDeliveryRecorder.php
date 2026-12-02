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
        $this->record($evento->subscription->subscribable_id, PushDelivery::SENT, null, $evento->subscription->endpoint ?? null);
    }

    public function failed(NotificationFailed $evento): void
    {
        $expirou = $evento->report->isSubscriptionExpired();

        $this->record(
            $evento->subscription->subscribable_id,
            $expirou ? PushDelivery::EXPIRED : PushDelivery::FAILED,
            $evento->report->getResponse()?->getStatusCode(),
            $evento->subscription->endpoint ?? null,
            $this->reasonOf($evento),
        );
    }

    /**
     * O motivo que o serviço de push deu (frase da resposta e, se vier, o corpo), sem endereço nem token e cortado: serve para separar chave
     * recusada de inscrição vencida, e não pode carregar dado de ninguém.
     */
    private function reasonOf(NotificationFailed $evento): ?string
    {
        try {
            $corpo = $evento->report->getResponse()?->getBody();
            $texto = trim($evento->report->getReason().' '.($corpo === null ? '' : (string) $corpo));
            $texto = (string) preg_replace('#https?://\S+#i', '[endereço]', $texto);
            $texto = (string) preg_replace('/\s+/', ' ', $texto);

            return $texto === '' ? null : mb_substr($texto, 0, 200);
        } catch (Throwable) {
            return null;
        }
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

    private function record(mixed $userId, string $status, ?int $http, ?string $endpoint = null, ?string $reason = null): void
    {
        $this->tally[$status]++;

        try {
            $servico = $endpoint === null ? null : (strtolower((string) parse_url($endpoint, PHP_URL_HOST)) ?: null);

            PushDelivery::create([
                'user_id' => (string) $userId,
                'kind' => $this->kind,
                'status' => $status,
                'service' => $servico === null ? null : mb_substr($servico, 0, 60),
                'http_status' => $http,
                'reason' => $reason,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
