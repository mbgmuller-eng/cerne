{{-- Os sete dias, cada bloco abre com o detalhe. Bloco tracejado: a atividade ainda não começou. --}}
@php $pontos = ['gym' => 'bg-orange-500', 'sport' => 'bg-blue-600', 'aer' => 'bg-emerald-600', 'wait' => 'bg-slate-400']; @endphp

<ul class="space-y-2" data-semana-montada>
    @foreach ($dias as $d => $blocos)
        <li class="grid gap-2 rounded-xl border border-slate-100 p-3 sm:grid-cols-[6rem_minmax(0,1fr)] dark:border-white/10" wire:key="{{ $prefixo }}-dia-{{ $d }}">
            <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $nomesDosDias[$d] }}</p>
            <div class="min-w-0 space-y-1.5">
                @forelse ($blocos as $i => $b)
                    <details class="rounded-lg border px-3 py-2 {{ $b['pending'] ? 'border-dashed border-slate-300 dark:border-white/20' : 'border-slate-200 dark:border-white/10' }}" wire:key="{{ $prefixo }}-bloco-{{ $d }}-{{ $i }}-{{ md5($b['title'].$b['meta']) }}">
                        <summary class="flex cursor-pointer flex-wrap items-center gap-x-2 text-sm">
                            <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-sm {{ $pontos[$b['dot']] }}"></span>
                            <span class="min-w-0 flex-1 font-medium text-slate-800 dark:text-slate-100">{{ $b['title'] }}</span>
                            <span class="text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ $b['meta'] }}</span>
                        </summary>
                        <div class="mt-2 space-y-1.5 border-t border-slate-100 pt-2 text-sm text-slate-600 dark:border-white/10 dark:text-slate-300">
                            @if ($b['note']) <p class="text-xs text-slate-500 dark:text-slate-400">{{ $b['note'] }}</p> @endif
                            @if ($b['steps'] !== [])
                                <ol class="list-decimal space-y-0.5 pl-5">@foreach ($b['steps'] as $passo)<li>{{ $passo }}</li>@endforeach</ol>
                            @endif
                            @if ($b['exercises'] !== [])
                                <ul class="divide-y divide-slate-100 dark:divide-white/10">
                                    @foreach ($b['exercises'] as $e)
                                        <li class="flex flex-wrap items-baseline justify-between gap-x-3 py-1">
                                            <span class="min-w-0 {{ $e['core'] ? 'font-medium text-saude-800 dark:text-saude-200' : '' }}">{{ $e['name'] }}{{ $e['core'] ? ' (abdômen)' : '' }}</span>
                                            <span class="text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ $e['dose'] }}@if ($e['rest']), pausa {{ $e['rest'] }} s @endif</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </details>
                @empty
                    <p class="text-sm text-slate-400 dark:text-slate-500">Descanso</p>
                @endforelse
            </div>
        </li>
    @endforeach
</ul>
<p class="text-xs text-slate-400">Toque em um bloco para ver o detalhe. Contorno tracejado: a atividade ainda não começou.</p>
