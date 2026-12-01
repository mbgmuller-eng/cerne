{{-- "Quando sai o resultado?" (EditsExamForecast), o mesmo na Agenda e no pedido de exame. Usa $painel e as propriedades forecast* da tela. --}}
@php
    $modos = ['same' => 'Tudo na mesma data', 'each' => 'Datas separadas', 'ready' => 'Já saiu', 'unknown' => 'Ainda não sei'];

    if (! $painel['comPedido']) {
        $modos = ['same' => 'Tenho a data', 'ready' => 'Já saiu', 'unknown' => 'Ainda não sei'];
    } elseif ($painel['exames']->count() === 1) {
        unset($modos['each']);
        $modos['same'] = 'Tenho a data';
    }

    $minimo = $painel['consulta']->scheduled_at->toDateString();
@endphp
<form wire:submit="saveForecast" class="mt-3 space-y-3 rounded-xl border border-dashed border-slate-300 p-3 dark:border-white/15" data-previsao-do-resultado data-write>
    <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $forecastEditing ? 'Data do resultado' : 'Exame confirmado. Quando sai o resultado?' }}</p>

    <x-acoes role="group" aria-label="Quando sai o resultado">
        @foreach ($modos as $valor => $rotulo)
            <x-acao :icone="$valor === 'ready' ? 'certo' : 'calendario'" wire:click="setForecastMode('{{ $valor }}')" aria-pressed="{{ $forecastMode === $valor ? 'true' : 'false' }}">{{ $rotulo }}</x-acao>
        @endforeach
    </x-acoes>

    @if ($forecastMode === 'same')
        <div class="flex flex-wrap items-end gap-3" wire:key="previsao-mesma">
            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data prevista</label>
                <input type="date" wire:model.live="forecastDate" min="{{ $minimo }}" class="input mt-1.5">
            </div>
            <x-acoes>
                @foreach ([1 => 'Amanhã', 3 => 'Em 3 dias', 7 => 'Em 7 dias', 15 => 'Em 15 dias'] as $dias => $rotulo)
                    <x-acao icone="calendario" wire:click="quickForecast({{ $dias }})" aria-pressed="{{ $forecastDate === today()->addDays($dias)->toDateString() ? 'true' : 'false' }}">{{ $rotulo }}</x-acao>
                @endforeach
            </x-acoes>
        </div>
    @elseif ($forecastMode === 'each')
        <div class="space-y-2" wire:key="previsao-separada">
            <ul class="divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($painel['exames'] as $exame)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="previsao-{{ $exame->id }}">
                        <span class="min-w-0 flex-1 basis-40 text-sm text-slate-800 dark:text-slate-200">{{ $exame->name }}</span>
                        <span class="flex flex-wrap items-center gap-3">
                            <input type="date" wire:model.live="forecastDates.{{ $exame->id }}" min="{{ $minimo }}" class="input w-auto" aria-label="Data prevista de {{ $exame->name }}" @disabled($forecastReady[$exame->id] ?? false)>
                            <label class="flex items-center gap-1.5 text-xs text-slate-600 dark:text-slate-300">
                                <input type="checkbox" wire:model.live="forecastReady.{{ $exame->id }}" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"> Já saiu
                            </label>
                        </span>
                    </li>
                @endforeach
            </ul>
            <div class="flex flex-wrap items-center gap-3">
                <x-acao icone="copiar" wire:click="repeatForecastDate">Repetir a primeira data nos vazios</x-acao>
                <span class="text-xs text-slate-400">Em branco fica como ainda não sei.</span>
            </div>
        </div>
    @elseif ($forecastMode === 'ready')
        <p class="text-xs text-slate-500 dark:text-slate-400">Depois de salvar, envie o PDF ou digite os valores.</p>
    @else
        <p class="text-xs text-slate-500 dark:text-slate-400">O exame fica como feito. Informe a data quando souber.</p>
    @endif

    @if (! $forecastEditing && $painel['comPedido'] && $painel['exames']->count() > 1)
        <details wire:ignore.self class="text-sm">
            <summary class="cursor-pointer text-xs text-slate-500 dark:text-slate-400">Algum exame não foi feito?</summary>
            <ul class="mt-2 space-y-1.5">
                @foreach ($painel['exames'] as $exame)
                    <li wire:key="fora-{{ $exame->id }}">
                        <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-200">
                            <input type="checkbox" wire:model.live="forecastNotDone" value="{{ $exame->id }}" class="mt-0.5 h-4 w-4 shrink-0 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                            <span class="min-w-0">{{ $exame->name }} <span class="text-xs text-slate-400">ficou de fora</span></span>
                        </label>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    <x-form-consequence :lines="$painel['consequencia']" />
    @error('forecast') <p class="text-sm text-red-700 dark:text-red-400" data-form-error>{{ $message }}</p> @enderror
    <div class="flex flex-wrap items-center gap-3">
        <button type="submit" class="btn-primary px-3 py-1.5 text-sm">Salvar</button>
        <x-acao tipo="editar" icone="x" wire:click="closeForecast">{{ $forecastEditing ? 'Fechar' : 'Informar depois' }}</x-acao>
    </div>
</form>
