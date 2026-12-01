<?php

namespace App\Livewire\Admin;

use App\Models\PushDelivery;
use App\Models\User;
use App\Support\DeliveryWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Avisos por push: quantas contas querem, quantas têm aparelho de verdade, em que serviço, e se o envio está chegando. Só o administrador e só
 * números e tipos de aviso: nome, e-mail, texto e endereço do aparelho não aparecem (e o registro de entrega nem os guarda).
 */
#[Layout('components.layouts.app')]
class AdminPush extends Component
{
    public function mount(): void
    {
        abort_unless(auth()->user()?->isPlatformAdmin(), 403);
    }

    public function render()
    {
        return view('livewire.admin.admin-push', [
            'contas' => $this->accounts(),
            'servicos' => $this->services(),
            'entregas' => $this->deliveries(),
            'esperando' => $this->waiting(),
            'janela' => (array) config('cerne.notifications.deliver_between'),
        ]);
    }

    /** @return array{total: int, want: int, with_device: int, want_without_device: int} */
    private function accounts(): array
    {
        $tipo = (new User)->getMorphClass();
        $comAparelho = DB::table('push_subscriptions')->where('subscribable_type', $tipo)->select('subscribable_id');

        return [
            'total' => User::query()->count(),
            'want' => User::query()->where('notify_push_enabled', true)->count(),
            'with_device' => User::query()->whereIn('id', $comAparelho)->count(),
            'want_without_device' => User::query()->where('notify_push_enabled', true)->whereNotIn('id', $comAparelho)->count(),
        ];
    }

    /** @return Collection<string, int> serviço de push (pelo endereço) => aparelhos. Só o nome do serviço sai daqui, nunca o endereço inteiro. */
    private function services(): Collection
    {
        return DB::table('push_subscriptions')->pluck('endpoint')
            ->map(function (string $endereco): string {
                $host = strtolower((string) parse_url($endereco, PHP_URL_HOST));

                return match (true) {
                    str_ends_with($host, 'push.apple.com') => 'Apple (iPhone e Safari)',
                    str_ends_with($host, 'googleapis.com') => 'Google (Android e Chrome)',
                    str_ends_with($host, 'mozilla.com') => 'Mozilla (Firefox)',
                    str_ends_with($host, 'windows.com'), str_ends_with($host, 'microsoft.com') => 'Microsoft (Edge)',
                    default => 'Outro',
                };
            })
            ->countBy()
            ->sortDesc();
    }

    /** @return array{totals: array{sent: int, failed: int, expired: int}, days: Collection<int, object>, kinds: Collection<int, object>, last: Collection<int, PushDelivery>} */
    private function deliveries(): array
    {
        $desde = CarbonImmutable::now()->subDays(30);
        $base = fn () => PushDelivery::query()->where('created_at', '>=', $desde);

        $totais = $base()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'totals' => [
                'sent' => (int) ($totais[PushDelivery::SENT] ?? 0),
                'failed' => (int) ($totais[PushDelivery::FAILED] ?? 0),
                'expired' => (int) ($totais[PushDelivery::EXPIRED] ?? 0),
            ],
            'days' => PushDelivery::query()->where('created_at', '>=', CarbonImmutable::now()->subDays(13)->startOfDay())
                ->selectRaw('date(created_at) as day, sum(status = ?) as sent, sum(status = ?) as failed, sum(status = ?) as expired', [PushDelivery::SENT, PushDelivery::FAILED, PushDelivery::EXPIRED])
                ->groupBy('day')->orderByDesc('day')->get(),
            'kinds' => $base()->selectRaw('kind, sum(status = ?) as sent, sum(status != ?) as lost', [PushDelivery::SENT, PushDelivery::SENT])
                ->groupBy('kind')->orderByRaw('count(*) desc')->limit(15)->get(),
            'last' => $base()->where('status', '!=', PushDelivery::SENT)->latest('created_at')->limit(10)->get(),
        ];
    }

    /** @return array{count: int, opens_at: ?CarbonImmutable} envios de e-mail e push segurando para a próxima janela de entrega */
    private function waiting(): array
    {
        $fila = DB::table('jobs')->where('available_at', '>', now()->timestamp);

        return ['count' => (clone $fila)->count(), 'opens_at' => DeliveryWindow::opensAt() ?? null];
    }
}
