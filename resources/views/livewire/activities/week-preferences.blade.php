@php $campo = 'block text-xs font-medium text-slate-500 dark:text-slate-400'; @endphp

<section class="card min-w-0 space-y-4 p-5" data-agenda-e-academia>
    <div>
        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">A minha agenda e a minha academia</h2>
        <p class="text-xs text-slate-400">O que já está no seu perfil vem preenchido.</p>
    </div>

    @if (session('prefs'))
        <p class="rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-900 dark:bg-emerald-500/10 dark:text-emerald-300">{{ session('prefs') }}</p>
    @endif

    <form wire:submit="save" class="space-y-4">
        <fieldset>
            <legend class="{{ $campo }}">Dias da academia e o tempo de cada um</legend>
            <ul class="mt-1.5 grid gap-2 sm:grid-cols-2">
                @foreach ($dias as $d => $nome)
                    <li class="flex items-center justify-between gap-2 rounded-lg border border-slate-100 px-3 py-1.5 dark:border-white/10" wire:key="agenda-{{ $d }}">
                        <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300"><input type="checkbox" wire:model.live="gymDays" value="{{ $d }}" class="h-4 w-4 shrink-0 rounded border-slate-300"> {{ $nome }}</label>
                        @if (in_array((string) $d, array_map('strval', $gymDays), true))
                            <label class="flex items-center gap-1 text-xs text-slate-500 dark:text-slate-400" wire:key="tempo-{{ $d }}"><span class="sr-only">Minutos na {{ $nome }}</span><input type="text" inputmode="numeric" wire:model.blur="dayMinutes.{{ $d }}" class="input w-16 px-2 py-1 text-right" maxlength="3"> min</label>
                        @endif
                    </li>
                @endforeach
            </ul>
        </fieldset>

        <div class="max-w-xs">
            <label class="{{ $campo }}">Quantos treinos diferentes</label>
            <select wire:model.live="workouts" class="select mt-1.5 w-full">@foreach (range(2, 6) as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach</select>
        </div>

        <div class="space-y-2" data-partes-do-corpo>
            <p class="text-xs text-slate-500 dark:text-slate-400">Em cada treino, escolha o foco e marque as partes do corpo. Cada parte marcada ganha ao menos um exercício.</p>
            @foreach ($split as $i => $foco)
                <x-gym.workout-parts :i="$i" :focos="$focos" :partes="$partesDoCorpo" wire:key="treino-partes-{{ $i }}-{{ count($split) }}" />
            @endforeach
        </div>

        <div class="space-y-1.5">
            <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-300"><input type="checkbox" wire:model.live="absEvery" class="mt-0.5 h-4 w-4 shrink-0 rounded border-slate-300"> Abdômen em todos os treinos</label>
            <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-300"><input type="checkbox" wire:model.live="cardio" class="mt-0.5 h-4 w-4 shrink-0 rounded border-slate-300"> Aeróbico dentro do treino de academia</label>
            <p class="text-xs text-slate-400">Desmarcado, o treino é só de força. O aeróbico do plano aparece separado, depois do treino ou em outro dia.</p>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div><label class="{{ $campo }}">Há quanto tempo treina</label><select wire:model.live="level" class="select mt-1.5 w-full">@foreach ($niveis as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach</select></div>
            <div><label class="{{ $campo }}">Onde você treina</label><select wire:model.live="equipment" class="select mt-1.5 w-full">@foreach ($equipamentos as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach</select></div>
        </div>

        <div>
            <label class="{{ $campo }}">O que você não quer fazer (opcional)</label>
            <textarea wire:model.blur="avoided" rows="2" class="input mt-1.5" placeholder="Um exercício por linha. Ex.: Afundo"></textarea>
            <p class="mt-1 text-xs text-slate-400">Escreva o nome como aparece na Academia. Esses não entram no treino montado.</p>
        </div>

        <x-form-consequence :lines="$consequencia" />
        <x-form-errors />
        <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn-primary px-4 py-2 text-sm">Guardar respostas</button>
            <button type="button" wire:click="preview" class="btn-secondary px-4 py-2 text-sm">Ver um treino com essa divisão</button>
        </div>
    </form>

    @error('gym') <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-500/10 dark:text-red-300" data-form-error>{{ $message }}</p> @enderror

    @if ($rascunho)
        <div class="space-y-3 rounded-xl border border-saude-800 p-4 dark:border-saude-200" data-rascunho-treino>
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white">Treino proposto</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400">{{ $temFase ? 'Os exercícios que você já faz têm preferência quando cabem na divisão.' : '' }} Montado por regras fixas, pelo nome dos exercícios. É uma sugestão, não uma prescrição.</p>
            @foreach ($rascunho['warnings'] as $aviso)
                <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-300">{{ $aviso }}</p>
            @endforeach
            @foreach ($rascunho['workouts'] as $i => $t)
                <details class="rounded-lg border border-slate-200 px-3 py-2 dark:border-white/10" wire:key="rascunho-{{ $variant }}-{{ $i }}" @if ($i === 0) open @endif>
                    <summary class="cursor-pointer text-sm font-medium text-slate-800 dark:text-slate-100">{{ $t['name'] }} · {{ $t['focus'] }} · {{ count($t['exercises']) }} exercícios</summary>
                    <x-gym.trains class="mt-2" :exercicios="array_map(fn ($e) => [$e['name'], \App\Enums\GymMuscleGroup::from($e['group_value'])], $t['exercises'])" />
                    <ul class="mt-2 divide-y divide-slate-100 text-sm dark:divide-white/10">
                        @foreach ($t['exercises'] as $e)
                            <li class="flex flex-wrap items-baseline justify-between gap-x-3 py-1">
                                <span class="min-w-0 {{ $e['group_value'] === 'core' ? 'font-medium text-saude-800 dark:text-saude-200' : 'text-slate-700 dark:text-slate-300' }}">{{ $e['name'] }}{{ $e['group_value'] === 'core' ? ' (abdômen)' : '' }}</span>
                                <span class="text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ $e['sets'] }} × {{ $e['duration'] ? $e['duration'].' s' : collect([$e['reps_min'], $e['reps_max']])->filter()->unique()->implode(' a ') }}@if ($e['rest']), pausa {{ $e['rest'] }} s @endif</span>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endforeach
            <x-form-consequence :lines="$consequenciaTreino" />
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" wire:click="saveGym" class="btn-primary px-4 py-2 text-sm">Salvar como fase nova</button>
                <button type="button" wire:click="another" class="btn-secondary px-3 py-2 text-sm">Sortear outros exercícios</button>
                <button type="button" wire:click="$set('previewing', false)" class="text-xs text-slate-400">Fechar sem salvar</button>
            </div>
        </div>
    @endif
</section>
