<?php

namespace App\Http\Controllers;

use App\Notifications\PushTest;
use App\Services\PushDeliveryRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Guarda a inscrição de push do navegador logado. Mesma forma de
 * ThemePreferenceController — o efeito imediato é do JS (resources/js/push.js),
 * esta rota só persiste pro servidor conseguir mandar notificação depois.
 */
class PushSubscriptionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        // "Entrar como": o aparelho é do administrador, não da conta que ele está vendo.
        abort_if($request->session()->has('impersonator_id'), 403);

        $validated = $request->validate([
            // O servidor ENVIA a notificação para este endereço: só https e só os serviços de push dos navegadores (senão vira requisição a rede interna).
            'endpoint' => ['required', 'string', 'max:500', 'url:https', function (string $atributo, mixed $valor, \Closure $falhar): void {
                $host = strtolower((string) parse_url((string) $valor, PHP_URL_HOST));
                $permitidos = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];
                $sufixos = ['.push.apple.com', '.push.services.mozilla.com', '.notify.windows.com', '.push.microsoft.com', '.googleapis.com'];

                $ok = in_array($host, $permitidos, true) || collect($sufixos)->contains(fn (string $s) => str_ends_with($host, $s));

                if (! $ok) {
                    $falhar('Serviço de notificação não reconhecido.');
                }
            }],
            'keys.p256dh' => ['required', 'string'],
            'keys.auth' => ['required', 'string'],
        ]);

        $request->user()->updatePushSubscription(
            $validated['endpoint'],
            $validated['keys']['p256dh'],
            $validated['keys']['auth'],
        );

        $request->user()->update(['notify_push_enabled' => true]);

        return response()->json(['ok' => true]);
    }

    /**
     * "Desativar neste aparelho": apaga só a inscrição deste aparelho (pelo endereço exato). A pessoa continua "querendo push" enquanto restar algum
     * outro aparelho dela.
     */
    public function destroy(Request $request): JsonResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403);

        $aparelho = $request->validate(['endpoint' => ['required', 'string', 'max:500']])['endpoint'];
        $usuario = $request->user();

        $usuario->deletePushSubscription($aparelho);
        $usuario->update(['notify_push_enabled' => $usuario->pushSubscriptions()->exists()]);

        return response()->json(['wanted' => $usuario->notify_push_enabled]);
    }

    /**
     * "Enviar um aviso de teste": sai na hora para os aparelhos da pessoa e responde o que aconteceu (chegou, falhou, aparelho que não existe
     * mais). É como ela confere que o aparelho recebe.
     */
    public function test(Request $request, PushDeliveryRecorder $gravador): JsonResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403);

        $usuario = $request->user();
        $aparelhos = $usuario->pushSubscriptions()->count();

        if ($aparelhos === 0) {
            return response()->json(['devices' => 0, 'sent' => 0, 'failed' => 0, 'expired' => 0]);
        }

        $gravador->resetTally();

        try {
            $usuario->notifyNow(new PushTest);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['devices' => $aparelhos, 'sent' => 0, 'failed' => $aparelhos, 'expired' => 0]);
        }

        return response()->json(['devices' => $aparelhos] + $gravador->tally());
    }}
