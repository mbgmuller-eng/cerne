@php $campo = 'block text-xs font-medium text-slate-500 dark:text-slate-400'; @endphp

<section class="card min-w-0 space-y-3 p-5" data-o-que-quero>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="min-w-0">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-white">O que quero fazer</h2>
            <p class="text-xs text-slate-400">Voltar, começar agora ou deixar para o futuro. O Cerne mostra onde caberia e só põe na semana quando você aceitar.</p>
        </div>
        <button type="button" wire:click="create" class="btn-secondary px-3 py-1.5 text-xs">+ Atividade</button>
    </div>

    @error('form') <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-500/10 dark:text-red-300" data-form-error>{{ $message }}</p> @enderror

    @if ($lista->isEmpty() && ! $open)
        <p class="text-sm text-slate-500 dark:text-slate-400">Conte o que você quer: nadar de novo, voltar a correr, experimentar pilates. Pode ser para agora ou para depois.</p>
    @endif

    <ul class="divide-y divide-slate-100 dark:divide-white/10">
        @foreach ($lista as $item)
            @php $w = $item['wish']; @endphp
            <li class="space-y-1.5 py-3" wire:key="desejo-{{ $w->id }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="min-w-0 text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $w->name() }} <span class="font-normal text-slate-500 dark:text-slate-400">· {{ mb_strtolower($w->intent->label()) }} · {{ $w->times_per_week }}x de {{ $w->minutes }} min</span></p>
                    <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $w->isStarted() ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-500/15 dark:text-emerald-300' : ($item['status']['ready'] ? 'bg-saude-200/40 text-saude-800 dark:bg-saude-800/40 dark:text-saude-200' : 'bg-slate-100 text-slate-600 dark:bg-white/10 dark:text-slate-300') }}">{{ $w->isStarted() ? 'Na semana' : ($item['status']['ready'] ? 'Chegou a hora' : 'Aguardando') }}</span>
                </div>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ $item['status']['text'] }}</p>
                @if ($w->activity === \App\Enums\ActivityType::Running)
                    <p class="text-xs text-slate-500 dark:text-slate-400">A corrida começa pelo programa próprio, na <a href="{{ route('health.activities.running') }}" wire:navigate class="underline">aba Corrida</a>, com as perguntas de prontidão.</p>
                @else
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ $w->isStarted() ? 'Entra em:' : 'Caberia em:' }} {{ implode(', ', $item['fit']) }}.</p>
                    <details class="text-xs text-slate-500 dark:text-slate-400">
                        <summary class="cursor-pointer text-saude-800 dark:text-saude-200">Como seria a primeira sessão</summary>
                        <ol class="mt-1 list-decimal pl-5">@foreach ($item['steps'] as $passo)<li>{{ $passo }}</li>@endforeach</ol>
                    </details>
                @endif
                <div class="flex flex-wrap items-center gap-3">
                    @if ($w->isStarted())
                        <button type="button" wire:click="pause('{{ $w->id }}')" class="text-xs text-slate-500 underline dark:text-slate-400">Tirar da semana</button>
                    @elseif ($w->activity !== \App\Enums\ActivityType::Running)
                        @if ($item['status']['ready'] || $w->start_when === \App\Enums\WishStart::Manual)
                            <button type="button" wire:click="start('{{ $w->id }}')" class="btn-primary px-3 py-1.5 text-xs">{{ $item['status']['ready'] ? 'Pôr na semana' : 'Quero começar agora' }}</button>
                        @endif
                    @endif
                    @if ($w->start_when === \App\Enums\WishStart::Clearance && ! $w->cleared_on)
                        <button type="button" wire:click="askClearance('{{ $w->id }}')" class="btn-secondary px-3 py-1.5 text-xs">Registrar liberação</button>
                    @endif
                    <button type="button" wire:click="edit('{{ $w->id }}')" class="text-xs text-slate-500 underline dark:text-slate-400">editar</button>
                </div>
                @if ($clearingId === $w->id)
                    <form wire:submit="saveClearance" class="space-y-2 rounded-xl border border-dashed border-slate-200 p-3 dark:border-white/10">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div><label class="{{ $campo }}">Quem liberou</label><input type="text" wire:model="clearedBy" class="input mt-1.5" maxlength="160"></div>
                            <div><label class="{{ $campo }}">Data</label><input type="date" wire:model="clearedOn" class="input mt-1.5" max="{{ now()->toDateString() }}"></div>
                        </div>
                        <x-form-consequence :lines="['O Cerne guarda o que você informar e não confere a liberação. A atividade só entra na semana quando você puser.']" />
                        <x-form-errors />
                        <div class="flex items-center gap-3"><button type="submit" class="btn-primary px-3 py-1.5 text-sm">Guardar</button><button type="button" wire:click="$set('clearingId', '')" class="text-xs text-slate-400">Cancelar</button></div>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($open)
        <form wire:submit="save" class="space-y-3 rounded-xl border border-dashed border-slate-200 p-3 dark:border-white/10">
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="{{ $campo }}">Atividade</label><select wire:model.live="activity" class="select mt-1.5 w-full">@foreach ($tipos as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach</select></div>
                <div><label class="{{ $campo }}">O que você quer</label><select wire:model="intent" class="select mt-1.5 w-full">@foreach ($intencoes as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach</select></div>
                @if ($activity === 'other')
                    <div class="sm:col-span-2" wire:key="nome-do-desejo"><label class="{{ $campo }}">Nome da atividade</label><input type="text" wire:model="customName" class="input mt-1.5" maxlength="60"></div>
                @endif
                <div><label class="{{ $campo }}">Vezes por semana</label><input type="text" inputmode="numeric" wire:model="times" class="input mt-1.5"></div>
                <div><label class="{{ $campo }}">Duração que você quer, em min</label><input type="text" inputmode="numeric" wire:model="minutes" class="input mt-1.5"></div>
                <div><label class="{{ $campo }}">Dia preferido (opcional)</label><select wire:model="weekday" class="select mt-1.5 w-full"><option value="">Tanto faz</option>@foreach ($dias as $d => $r)<option value="{{ $d }}">{{ $r }}</option>@endforeach</select></div>
                <div><label class="{{ $campo }}">Quando começar</label><select wire:model.live="startWhen" class="select mt-1.5 w-full">@foreach ($quandos as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach</select></div>
                @if ($startWhen === 'date')
                    <div wire:key="a-partir-de"><label class="{{ $campo }}">A partir de</label><input type="date" wire:model="startOn" class="input mt-1.5"></div>
                @elseif ($startWhen === 'weeks')
                    <div wire:key="quantas-semanas"><label class="{{ $campo }}">Quantas semanas cumpridas</label><input type="text" inputmode="numeric" wire:model="startWeeks" class="input mt-1.5"></div>
                @endif
            </div>
            <div><label class="{{ $campo }}">Por que você quer (opcional)</label><input type="text" wire:model="reason" class="input mt-1.5" maxlength="300" placeholder="Ex.: condicionamento"></div>
            <div>
                <label class="{{ $campo }}">O seu histórico (opcional)</label>
                <textarea wire:model="history" rows="2" class="input mt-1.5" maxlength="600" placeholder="Já fazia? Há quanto tempo parou? O que consegue hoje?"></textarea>
            </div>
            <x-form-consequence :lines="$consequencia" />
            <x-form-errors />
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="btn-primary px-3 py-1.5 text-sm">{{ $editingId ? 'Salvar alterações' : 'Guardar' }}</button>
                <button type="button" wire:click="$set('open', false)" class="text-xs text-slate-400">Cancelar</button>
                @if ($editingId)
                    <button type="button" wire:click="remove('{{ $editingId }}')" wire:confirm="Tirar da lista? O que já está no diário continua." class="text-xs text-slate-400 hover:text-red-700">Tirar da lista</button>
                @endif
            </div>
        </form>
    @endif
</section>
