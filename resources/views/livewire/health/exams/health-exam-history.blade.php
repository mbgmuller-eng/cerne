<div class="space-y-6" @if ($lendo > 0) wire:poll.5s @endif>
    <div>
        <a href="{{ route('health.exams.index') }}" wire:navigate class="text-xs text-slate-500 hover:underline dark:text-slate-400">← Exames</a>
        <h1 class="mt-1 font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Laudos antigos</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Suba de uma vez os exames dos últimos anos. Cada um é lido, você confere, e ele entra no histórico, na comparação e nos Documentos.</p>
    </div>

    @if ($pessoas->count() > 1)
        <div class="max-w-xs">
            <label for="pessoa-laudos" class="block text-xs font-medium text-slate-500 dark:text-slate-400">De quem são os laudos</label>
            <select id="pessoa-laudos" wire:model.live="memberId" class="select mt-1.5 w-full">
                @foreach ($pessoas as $p)
                    <option value="{{ $p->id }}">{{ $p->name }}</option>
                @endforeach
            </select>
        </div>
    @endif

    {{-- 1. Subir ----------------------------------------------------------- --}}
    @if ($podeEscrever)
        <section class="card space-y-4 p-5" data-write data-subir-laudos>
            <p class="eyebrow">Subir laudos</p>

            @if (! $disponivel)
                <p class="text-sm text-slate-600 dark:text-slate-300">A leitura automática não está disponível agora. Você pode <a href="{{ route('health.exams.manual') }}" wire:navigate class="underline">digitar o resultado à mão</a>.</p>
            @else
                <label
                    for="arquivos-antigos"
                    x-data="{ sobre: false }"
                    x-on:dragover.prevent="sobre = true"
                    x-on:dragleave.prevent="sobre = false"
                    x-on:drop.prevent="sobre = false; $refs.campo.files = $event.dataTransfer.files; $refs.campo.dispatchEvent(new Event('change', { bubbles: true }))"
                    x-bind:class="sobre ? 'border-saude-800 bg-saude-200/30 dark:border-saude-200 dark:bg-saude-800/30' : 'border-slate-200 dark:border-white/15'"
                    class="block cursor-pointer rounded-xl border-2 border-dashed p-6 text-center"
                    data-area-de-soltar
                >
                    <span class="block text-sm font-semibold text-slate-900 dark:text-white">Solte aqui os arquivos, ou toque para escolher</span>
                    <span class="mt-1 block text-sm text-slate-500 dark:text-slate-400">Pode escolher vários de uma vez: PDF ou foto (JPG, PNG, WEBP), de qualquer ano e de qualquer tipo de exame.</span>
                    <span class="mt-1 block text-xs text-slate-400">Cada arquivo até {{ config('cerne.ai.max_upload_mb') }} MB. Fotos grandes são reduzidas só para a leitura.</span>
                    <input id="arquivos-antigos" x-ref="campo" type="file" multiple wire:model="novos" data-campo-laudos
                        accept="application/pdf,image/jpeg,image/png,image/webp,.pdf,.jpg,.jpeg,.png,.webp" class="sr-only">
                </label>
                <p wire:loading wire:target="novos" class="text-xs text-slate-400">Carregando os arquivos...</p>
                @foreach ($errors->get('novos') as $mensagem)
                    <p class="text-sm text-red-700 dark:text-red-400" data-erro-arquivo>{{ $mensagem }}</p>
                @endforeach

                <p class="text-xs text-slate-500 dark:text-slate-400" data-limite-leituras>Leituras que ainda cabem hoje neste perfil: <strong>{{ $restantes }}</strong> de {{ $limite }}.</p>

                @if (count($fila) > 0)
                    <div class="space-y-2" data-fila-de-envio>
                        <p class="text-sm font-medium text-slate-800 dark:text-slate-200">{{ count($fila) === 1 ? '1 arquivo na fila' : count($fila).' arquivos na fila' }}</p>
                        @if (count($fila) > $restantes)
                            <p class="rounded-xl bg-amber-100 p-3 text-sm text-amber-900 dark:bg-amber-500/15 dark:text-amber-200" data-passa-do-limite>
                                Hoje cabem {{ $restantes }}. Os outros {{ count($fila) - $restantes }} continuam na fila: envie depois, quando o limite do dia voltar.
                            </p>
                        @endif
                        <ul class="space-y-1.5">
                            @foreach ($fila as $i => $arquivo)
                                <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-100 px-3 py-2 text-sm dark:border-white/10" wire:key="fila-{{ $i }}-{{ $arquivo->getFilename() }}">
                                    <span class="min-w-0 break-all text-slate-800 dark:text-slate-200">{{ $arquivo->getClientOriginalName() }}</span>
                                    <x-acao tipo="remover" icone="x" wire:click="removeFromQueue({{ $i }})">Tirar</x-acao>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($resultado !== null)
                    <div class="space-y-1 rounded-xl border border-slate-200 p-3 text-sm dark:border-white/10" data-resultado-do-envio>
                        @if ($resultado['enviados'] > 0)
                            <p class="text-emerald-800 dark:text-emerald-300">{{ $resultado['enviados'] === 1 ? '1 arquivo enviado para leitura.' : $resultado['enviados'].' arquivos enviados para leitura.' }} A leitura leva alguns minutos: avisamos quando terminar.</p>
                        @endif
                        @foreach ($resultado['repetidos'] as $nome)
                            <p class="text-amber-800 dark:text-amber-300">{{ $nome }}: este arquivo já foi enviado antes, então não foi lido de novo.</p>
                        @endforeach
                        @foreach ($resultado['falhas'] as $falha)
                            <p class="text-red-700 dark:text-red-400">{{ $falha }}</p>
                        @endforeach
                        @if ($resultado['sobra'] > 0)
                            <p class="text-slate-600 dark:text-slate-300">{{ $resultado['sobra'] === 1 ? '1 arquivo ficou na fila' : $resultado['sobra'].' arquivos ficaram na fila' }}: o limite de leituras do dia acabou.</p>
                        @endif
                    </div>
                @endif
                @error('fila') <p class="text-sm text-red-700 dark:text-red-400">{{ $message }}</p> @enderror

                <x-form-consequence :lines="$consequencia" />

                <div class="flex flex-wrap items-center gap-3">
                    <button type="button" wire:click="send" wire:loading.class="opacity-50 pointer-events-none" wire:target="send"
                        class="btn-primary px-4 py-2 text-sm disabled:cursor-not-allowed disabled:opacity-50" @disabled(count($fila) === 0 || $restantes === 0) data-enviar-laudos>
                        {{ count($fila) > $restantes && $restantes > 0 ? 'Enviar os '.$restantes.' primeiros para leitura' : 'Enviar para leitura' }}
                    </button>
                    <a href="{{ route('health.exams.manual') }}" wire:navigate class="btn-ghost px-3 py-2 text-sm">Digitar à mão</a>
                </div>
            @endif
        </section>
    @endif

    {{-- 2. Em andamento ------------------------------------------------------ --}}
    @if ($leituras->isNotEmpty())
        <section class="card space-y-3 p-5" data-laudos-em-andamento>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="eyebrow">Em andamento</p>
                @if ($prontas > 0 && $primeira)
                    <a href="{{ route('health.exams.reading', ['leitura' => $primeira->id, 'fila' => 1]) }}" wire:navigate class="btn-primary px-3 py-2 text-sm" data-conferir-agora>
                        {{ $prontas === 1 ? 'Conferir o laudo pronto' : 'Conferir os '.$prontas.' prontos, um por um' }}
                    </a>
                @endif
            </div>
            @if ($lendo > 0)
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ $lendo === 1 ? '1 está sendo lido' : $lendo.' estão sendo lidos' }}. Você pode sair desta tela.</p>
            @endif
            <ul class="space-y-1.5">
                @foreach ($leituras as $l)
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-100 px-3 py-2 text-sm dark:border-white/10" wire:key="leitura-{{ $l->id }}">
                        <span class="min-w-0 break-all text-slate-800 dark:text-slate-200">{{ $variasPessoas ? $l->member->name.' · ' : '' }}{{ $l->original_filename }}</span>
                        <span class="flex flex-wrap items-center gap-2">
                            @switch($l->status)
                                @case(\App\Enums\ProcessingStatus::Completed)
                                    <span class="rounded-full bg-saude-200/40 px-2 py-0.5 text-xs font-medium text-saude-800 dark:bg-saude-800/40 dark:text-saude-200">Pronto para conferir</span>
                                    @break
                                @case(\App\Enums\ProcessingStatus::Failed)
                                    <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-900 dark:bg-red-500/15 dark:text-red-300">Não deu para ler</span>
                                    @break
                                @default
                                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900 dark:bg-amber-500/15 dark:text-amber-300">Lendo...</span>
                            @endswitch
                            <x-acao icone="abrir" :href="route('health.exams.reading', $l->id)" wire:navigate>Abrir</x-acao>
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- 3. Histórico --------------------------------------------------------- --}}
    <section class="card space-y-4 p-5" data-historico-de-laudos>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <p class="eyebrow">Histórico</p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $total === 1 ? '1 laudo guardado' : $total.' laudos guardados' }}</p>
            </div>
            <a href="{{ route('health.exams.results', ['pessoa' => $memberId]) }}" wire:navigate class="btn-secondary px-3 py-2 text-sm">Ver a evolução de cada resultado</a>
        </div>

        @if ($total === 0)
            <p class="text-sm text-slate-600 dark:text-slate-300" data-sem-laudos>Nenhum laudo guardado ainda. Os que você conferir aparecem aqui, por ano.</p>
        @else
            @if ($areas->count() > 1)
                <div class="flex flex-wrap gap-2" role="group" aria-label="Filtrar por área">
                    <button type="button" wire:click="$set('area', '')" aria-pressed="{{ $area === '' ? 'true' : 'false' }}"
                        @class(['rounded-full border px-3 py-1 text-xs font-medium', 'border-transparent bg-saude-200/50 text-saude-800 dark:bg-saude-800/50 dark:text-saude-200' => $area === '', 'border-slate-200 text-slate-600 dark:border-white/15 dark:text-slate-300' => $area !== ''])>Todas</button>
                    @foreach ($areas as $a)
                        <button type="button" wire:click="$set('area', @js($a))" aria-pressed="{{ $area === $a ? 'true' : 'false' }}" wire:key="area-{{ $a }}"
                            @class(['rounded-full border px-3 py-1 text-xs font-medium', 'border-transparent bg-saude-200/50 text-saude-800 dark:bg-saude-800/50 dark:text-saude-200' => $area === $a, 'border-slate-200 text-slate-600 dark:border-white/15 dark:text-slate-300' => $area !== $a])>{{ $a }}</button>
                    @endforeach
                </div>
            @endif

            <div class="space-y-5">
                @foreach ($anos as $ano => $itens)
                    <div class="space-y-2" wire:key="ano-{{ $ano }}">
                        <h2 class="font-display text-xl font-semibold text-saude-800 dark:text-saude-200">{{ $ano }}</h2>
                        @foreach ($itens as $item)
                            @php
                                $r = $item['report'];
                                $titulo = $r->exam_name ?: ($r->values->take(3)->pluck('name')->implode(', ').($r->values->count() > 3 ? ' e mais '.($r->values->count() - 3) : ''));
                            @endphp
                            <div class="rounded-xl border border-slate-100 px-3 py-2.5 dark:border-white/10" wire:key="laudo-{{ $r->id }}" data-laudo-guardado>
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <span class="min-w-0 text-sm font-semibold text-slate-900 dark:text-white">{{ $titulo !== '' ? $titulo : 'Resultado de exames' }}</span>
                                    <span class="text-xs text-slate-500 dark:text-slate-400">{{ $r->performed_on->format('d/m/Y') }}</span>
                                </div>
                                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs">
                                    <span class="text-slate-500 dark:text-slate-400">{{ $r->lab ?: 'Local não informado' }}</span>
                                    <span class="rounded-full border border-slate-200 px-2 py-0.5 text-slate-600 dark:border-white/15 dark:text-slate-300">{{ $item['area'] }}</span>
                                    @if ($r->document)
                                        <span class="rounded-full bg-emerald-100 px-2 py-0.5 font-medium text-emerald-900 dark:bg-emerald-500/15 dark:text-emerald-300">Arquivo em Documentos</span>
                                    @endif
                                </div>
                                @if ($podeEscrever)
                                    <x-acoes class="mt-2">
                                        <x-acao data-write data-editar-laudo :href="route('health.exams.report.edit', $r->id)" wire:navigate>Editar</x-acao>
                                        @if ($r->document)
                                            <x-acao icone="abrir" :href="route('documents.vault.file', $r->document->id)" target="_blank" rel="noopener">Abrir o arquivo</x-acao>
                                        @endif
                                    </x-acoes>
                                @elseif ($r->document)
                                    <x-acoes class="mt-2">
                                        <x-acao icone="abrir" :href="route('documents.vault.file', $r->document->id)" target="_blank" rel="noopener">Abrir o arquivo</x-acao>
                                    </x-acoes>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @endif
    </section>
</div>
