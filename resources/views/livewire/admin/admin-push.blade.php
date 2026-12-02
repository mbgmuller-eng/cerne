{{-- Ao vivo: a tela se atualiza sozinha. --}}
<div class="space-y-6" wire:poll.60s>

    <div>
        <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Avisos</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
            O push está chegando? Quantas contas querem, quantas têm aparelho e o resultado dos envios. Só números: nenhum nome, texto ou endereço de aparelho.
        </p>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-resumo-push>
        <div class="card p-5">
            <p class="eyebrow">Querem push</p>
            <p class="figure mt-2 text-3xl font-medium text-slate-900 dark:text-white">{{ $contas['want'] }}</p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">de {{ $contas['total'] }} contas</p>
        </div>
        <div class="card p-5">
            <p class="eyebrow">Com aparelho</p>
            <p class="figure mt-2 text-3xl font-medium text-slate-900 dark:text-white">{{ $contas['with_device'] }}</p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">contas com pelo menos um aparelho inscrito</p>
        </div>
        <div class="card p-5">
            <p class="eyebrow">Querem, sem aparelho</p>
            <p class="figure mt-2 text-3xl font-medium {{ $contas['want_without_device'] > 0 ? 'text-amber-700 dark:text-amber-400' : 'text-slate-900 dark:text-white' }}">{{ $contas['want_without_device'] }}</p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">o aparelho se reinscreve sozinho quando a pessoa abre o app</p>
        </div>
        <div class="card p-5">
            <p class="eyebrow">Esperando a janela</p>
            <p class="figure mt-2 text-3xl font-medium text-slate-900 dark:text-white">{{ $esperando['count'] }}</p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                envios segurados para {{ $janela[0] ?? '08:00' }}{{ isset($janela[1]) ? ' (janela até '.$janela[1].')' : '' }}
            </p>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <section class="card space-y-3 p-5">
            <p class="eyebrow">Últimos 30 dias</p>
            <dl class="grid grid-cols-3 gap-3 text-center">
                <div><dd class="figure text-2xl font-medium text-emerald-700 dark:text-emerald-400">{{ $entregas['totals']['sent'] }}</dd><dt class="text-xs text-slate-500 dark:text-slate-400">chegaram</dt></div>
                <div><dd class="figure text-2xl font-medium {{ $entregas['totals']['failed'] > 0 ? 'text-red-700 dark:text-red-400' : 'text-slate-900 dark:text-white' }}">{{ $entregas['totals']['failed'] }}</dd><dt class="text-xs text-slate-500 dark:text-slate-400">falharam</dt></div>
                <div><dd class="figure text-2xl font-medium text-slate-900 dark:text-white">{{ $entregas['totals']['expired'] }}</dd><dt class="text-xs text-slate-500 dark:text-slate-400">aparelho não existe mais</dt></div>
            </dl>
            @if ($entregas['totals']['sent'] + $entregas['totals']['failed'] + $entregas['totals']['expired'] === 0)
                <p class="text-xs text-slate-400">Nenhum envio registrado ainda. O registro começa com esta versão.</p>
            @endif
        </section>

        <section class="card space-y-3 p-5">
            <p class="eyebrow">Aparelhos por serviço</p>
            @forelse ($servicos as $servico => $quantos)
                <div class="flex items-center justify-between text-sm text-slate-700 dark:text-slate-300"><span>{{ $servico }}</span><span class="figure">{{ $quantos }}</span></div>
            @empty
                <p class="text-xs text-slate-400">Nenhum aparelho inscrito.</p>
            @endforelse
        </section>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <section class="card overflow-hidden p-0">
            <p class="eyebrow px-5 pt-5">Por dia (14 dias)</p>
            @if ($entregas['days']->isEmpty())
                <p class="px-5 py-6 text-xs text-slate-400">Sem envios no período.</p>
            @else
                <table class="mt-2 w-full text-left text-sm">
                    <thead class="text-xs text-slate-500 dark:text-slate-400"><tr><th class="px-5 py-2 font-medium">Dia</th><th class="px-3 py-2 text-right font-medium">Chegaram</th><th class="px-3 py-2 text-right font-medium">Falharam</th><th class="px-5 py-2 text-right font-medium">Sem aparelho</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-white/10">
                        @foreach ($entregas['days'] as $dia)
                            <tr><td class="px-5 py-2">{{ \Carbon\Carbon::parse($dia->day)->format('d/m') }}</td><td class="px-3 py-2 text-right tabular-nums">{{ (int) $dia->sent }}</td><td class="px-3 py-2 text-right tabular-nums">{{ (int) $dia->failed }}</td><td class="px-5 py-2 text-right tabular-nums">{{ (int) $dia->expired }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="card overflow-hidden p-0">
            <p class="eyebrow px-5 pt-5">Por tipo de aviso (30 dias)</p>
            @if ($entregas['kinds']->isEmpty())
                <p class="px-5 py-6 text-xs text-slate-400">Sem envios no período.</p>
            @else
                <table class="mt-2 w-full text-left text-sm">
                    <thead class="text-xs text-slate-500 dark:text-slate-400"><tr><th class="px-5 py-2 font-medium">Aviso</th><th class="px-3 py-2 text-right font-medium">Chegaram</th><th class="px-5 py-2 text-right font-medium">Não chegaram</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-white/10">
                        @foreach ($entregas['kinds'] as $tipo)
                            <tr><td class="px-5 py-2">{{ \Illuminate\Support\Str::headline($tipo->kind) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ (int) $tipo->sent }}</td><td class="px-5 py-2 text-right tabular-nums">{{ (int) $tipo->lost }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>

    @if ($entregas['last']->isNotEmpty())
        <section class="card space-y-2 p-5" data-ultimas-falhas>
            <p class="eyebrow">Últimos envios que não chegaram</p>
            @foreach ($entregas['last'] as $falha)
                <p class="text-sm text-slate-700 dark:text-slate-300">
                    {{ $falha->created_at->format('d/m H:i') }} · {{ \Illuminate\Support\Str::headline($falha->kind) }} ·
                    {{ $falha->status === 'expired' ? 'o aparelho não existe mais (a inscrição foi apagada)' : 'falhou' }}{{ $falha->http_status ? ' (resposta '.$falha->http_status.')' : '' }}
                    @if ($falha->service) · {{ $falha->service }} @endif
                    @if ($falha->reason) · <span class="text-slate-500 dark:text-slate-400">{{ $falha->reason }}</span> @endif
                </p>
            @endforeach
        </section>
    @endif
</div>
