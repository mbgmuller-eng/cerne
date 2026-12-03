<div data-write data-envio-laudo x-on:exam-upload-opened="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">
    @if (! $open)
        <button type="button" wire:click="$set('open', true)" class="btn-secondary px-3 py-2 text-sm">Enviar laudo (PDF ou foto)</button>
    @else
        <form wire:submit="send" class="space-y-3 rounded-xl border border-dashed border-slate-200 p-3 dark:border-white/10">
            @if (! $disponivel)
                <p class="text-sm text-slate-600 dark:text-slate-300">A leitura automática não está disponível agora. Digite o resultado à mão.</p>
            @else
                @if ($doCompromisso)
                    <p class="text-sm text-slate-700 dark:text-slate-200" data-laudo-do-compromisso>Laudo de <strong>{{ $doCompromisso->title }}</strong>, feito em {{ $doCompromisso->scheduled_at->format('d/m/Y') }}.</p>
                @elseif ($dosExames->isNotEmpty())
                    <p class="text-sm text-slate-700 dark:text-slate-200">Laudo de <strong>{{ $dosExames->pluck('name')->implode(', ') }}</strong>.</p>
                @endif
                @if ($pessoas->count() > 1 && ! $doCompromisso)
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">De quem é o laudo</label>
                        <select wire:model="memberId" class="select mt-1.5 w-full">
                            @foreach ($pessoas as $p)
                                <option value="{{ $p->id }}">{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label for="arquivo-laudo" class="block text-xs font-medium text-slate-500 dark:text-slate-400">Arquivo do laudo (PDF ou foto)</label>
                    <input
                        id="arquivo-laudo"
                        type="file"
                        wire:model="arquivo"
                        accept="application/pdf,image/jpeg,image/png,image/webp,.pdf,.jpg,.jpeg,.png,.webp"
                        data-campo-laudo
                        class="mt-1.5 block w-full cursor-pointer rounded-lg border border-slate-200 bg-white text-sm text-slate-600 file:mr-3 file:cursor-pointer file:rounded-l-lg file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-medium file:text-slate-700 hover:file:bg-slate-200 dark:file:bg-slate-700 dark:file:text-slate-200 dark:hover:file:bg-slate-600 dark:border-white/10 dark:bg-white/5 dark:text-slate-300"
                    >
                    <p class="mt-1 text-xs text-slate-400">Toque em Escolher arquivo e selecione o PDF ou a foto do laudo. Depois toque em Enviar para leitura.</p>
                    <p wire:loading wire:target="arquivo" class="mt-1 text-xs text-slate-400">Carregando o arquivo...</p>
                    @if ($arquivo)
                        <p wire:loading.remove wire:target="arquivo" class="mt-1.5 text-sm font-medium text-emerald-800 dark:text-emerald-300" data-laudo-escolhido>Arquivo escolhido: {{ $arquivo->getClientOriginalName() }}</p>
                    @endif
                    <p class="mt-1 text-xs text-slate-400">Leituras que ainda cabem hoje neste perfil: {{ $restantes }}.</p>
                </div>
                <x-form-consequence :lines="$consequencia" />
            @endif
            <x-form-errors />
            <div class="flex flex-wrap items-center gap-3">
                @if ($disponivel)
                    {{-- Sem arquivo escolhido não há o que enviar: o botão só abre depois que o arquivo chegou ao servidor. Só o servidor decide o "disabled": wire:loading.attr="disabled" junto com @disabled deixava o botão preso fechado depois do envio do arquivo. --}}
                    <button type="submit" class="btn-primary px-3 py-1.5 text-sm disabled:cursor-not-allowed disabled:opacity-50" @disabled(! $arquivo) wire:loading.class="opacity-50 pointer-events-none" wire:target="send" data-enviar-laudo>Enviar para leitura</button>
                @endif
                <x-acao icone="x" wire:click="close">Cancelar</x-acao>
            </div>
        </form>
    @endif
</div>
