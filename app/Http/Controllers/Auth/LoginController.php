<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TrustedDeviceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Login por POST HTML puro, deliberadamente sem Livewire.
 *
 * Um formulário de autenticação não ganha nada com reatividade e perde
 * bastante: gerenciadores de senha preenchem campos sem disparar eventos
 * de input, e o binding do Livewire não enxerga o valor preenchido — o
 * usuário clica em "Entrar" e nada acontece. Com POST nativo, o navegador
 * envia o que está no campo, venha de onde vier.
 */
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ], attributes: [
            'email' => 'e-mail',
            'password' => 'senha',
        ]);

        $this->ensureIsNotRateLimited($request);

        // Conta com segundo passo: confere a senha SEM abrir a sessão e manda para a tela do código. A sessão só nasce
        // depois que o código confere (TwoFactorChallengeController), então senha certa sozinha não entra.
        $candidato = User::query()->where('email', $credentials['email'])->first();

        if ($candidato !== null && $candidato->is_active && $candidato->hasTwoFactor() && Auth::validate([...$credentials, 'is_active' => true])) {
            RateLimiter::clear($this->throttleKey($request));

            // Navegador em que a pessoa escolheu "confiar" (ainda dentro do prazo): a senha conferiu e o código é dispensado. O token do cookie troca a cada uso.
            $confiaveis = app(TrustedDeviceService::class);
            $dispositivo = $confiaveis->recognize($candidato, $request);

            if ($dispositivo !== null) {
                Auth::login($candidato, $request->boolean('remember'));
                $request->session()->regenerate();
                $candidato->forceFill(['last_login_at' => now()])->save();

                return redirect()->intended(route('dashboard'))->withCookie($confiaveis->renew($dispositivo, $candidato, $request));
            }

            $request->session()->regenerate();
            $request->session()->put(TwoFactorChallengeController::SESSION_KEY, [
                'id' => $candidato->id,
                'remember' => $request->boolean('remember'),
                'expires_at' => now()->addMinutes(10)->timestamp,
            ]);

            return redirect()->route('two-factor.challenge');
        }

        $entrou = Auth::attempt(
            [...$credentials, 'is_active' => true],
            $request->boolean('remember'),
        );

        if (! $entrou) {
            RateLimiter::hit($this->throttleKey($request));

            throw ValidationException::withMessages([
                // Mensagem genérica de propósito: distinguir "e-mail não
                // existe" de "senha errada" entregaria quais endereços
                // têm conta no sistema.
                'email' => 'Essas credenciais não conferem.',
            ]);
        }

        RateLimiter::clear($this->throttleKey($request));
        $request->session()->regenerate();

        Auth::user()->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        // O navegador manda o aparelho em que a pessoa estava (resources/js/push.js): sem isto o push de quem saiu continuaria chegando a quem usar
        // o aparelho depois, e os avisos trazem título de consulta e de conta. Só apaga o aparelho DESTA conta, pelo endereço exato.
        $aparelho = $request->input('push_endpoint');

        if ($request->user() !== null && is_string($aparelho) && $aparelho !== '') {
            $request->user()->deletePushSubscription(mb_substr($aparelho, 0, 500));
        }

        Auth::logout();        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /** Cinco tentativas por minuto para a dupla e-mail + IP. */
    protected function ensureIsNotRateLimited(Request $request): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey($request), maxAttempts: 5)) {
            return;
        }

        $seconds = RateLimiter::availableIn($this->throttleKey($request));

        throw ValidationException::withMessages([
            'email' => "Muitas tentativas. Tente novamente em {$seconds} segundos.",
        ]);
    }

    protected function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower((string) $request->input('email')).'|'.$request->ip());
    }
}
