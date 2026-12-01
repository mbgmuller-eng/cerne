{{-- "Já guardei o resultado" (LinksStoredResult), no exame marcado direto na Agenda. Usa $painel. --}}
<form wire:submit="saveStored" class="mt-3 space-y-3 rounded-xl border border-dashed border-slate-300 p-3 dark:border-white/15" data-resultado-ja-guardado data-write>
    <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">Qual resultado é deste exame?</p>

    @if ($painel['resultados']->isEmpty())
        <p class="text-xs text-slate-500 dark:text-slate-400">Não há resultado guardado desta pessoa no Cerne.</p>
    @endif

    <ul class="max-h-64 space-y-1.5 overflow-y-auto">
        @foreach ($painel['resultados'] as $laudo)
            <li wire:key="guardado-{{ $laudo->id }}">
                <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-200">
                    <input type="radio" wire:model.live="storedChoice" value="{{ $laudo->id }}" class="mt-0.5 h-4 w-4 shrink-0 border-slate-300 text-brand-600 focus:ring-brand-500">
                    <span class="min-w-0">
                        {{ $laudo->performed_on->format('d/m/Y') }} · {{ $laudo->exam_name ?? 'Resultados de exames' }}{{ $laudo->lab ? ' · '.$laudo->lab : '' }}
                        @if ($laudo->isValues())
                            <span class="block truncate text-xs text-slate-400">{{ $laudo->values->pluck('name')->implode(', ') }}</span>
                        @endif
                    </span>
                </label>
            </li>
        @endforeach
        <li>
            <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-200">
                <input type="radio" wire:model.live="storedChoice" value="none" class="mt-0.5 h-4 w-4 shrink-0 border-slate-300 text-brand-600 focus:ring-brand-500">
                <span class="min-w-0">Não ligar a nenhum, só parar de esperar</span>
            </label>
        </li>
    </ul>

    <x-form-consequence :lines="$painel['consequencia']" />
    @error('stored') <p class="text-sm text-red-700 dark:text-red-400" data-form-error>{{ $message }}</p> @enderror
    <div class="flex flex-wrap items-center gap-3">
        <button type="submit" class="btn-primary px-3 py-1.5 text-sm">Salvar</button>
        <x-acao icone="x" wire:click="closeStored">Fechar</x-acao>
    </div>
</form>
