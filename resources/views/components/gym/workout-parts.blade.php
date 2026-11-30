@props(['i', 'focos', 'partes', 'time' => null])

{{-- Um treino da divisão: o foco e, dentro dele, as partes do corpo que ganham exercício. Usa as propriedades split e parts da tela dona. --}}
<fieldset class="rounded-xl border border-slate-200 p-3 dark:border-white/10" data-treino-partes="{{ $i }}">
    <legend class="px-1 text-sm font-semibold text-slate-800 dark:text-slate-200">Treino {{ chr(65 + $i) }}@if ($time) <span class="font-normal text-slate-400">· {{ $time }}</span>@endif</legend>

    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400" for="foco-{{ $i }}">Foco do treino</label>
    <select id="foco-{{ $i }}" wire:model.live="split.{{ $i }}" class="select mt-1 w-full sm:w-72">
        @foreach ($focos as $valor => $rotulo) <option value="{{ $valor }}">{{ $rotulo }}</option> @endforeach
    </select>

    <p class="mt-3 text-xs font-medium text-slate-500 dark:text-slate-400">Partes do corpo neste treino</p>
    <div class="mt-1.5 flex flex-wrap gap-2">
        @foreach ($partes as $valor => $rotulo)
            <label class="cursor-pointer" wire:key="parte-{{ $i }}-{{ $valor }}">
                <input type="checkbox" wire:model.live="parts.{{ $i }}" value="{{ $valor }}" class="peer sr-only">
                <span class="block rounded-full border border-slate-300 px-3 py-1.5 text-xs text-slate-600 peer-checked:border-saude-800 peer-checked:bg-saude-800 peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-saude-800/60 dark:border-white/15 dark:text-slate-300">{{ $rotulo }}</span>
            </label>
        @endforeach
    </div>
    @error("parts.$i") <p class="mt-1.5 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
</fieldset>
