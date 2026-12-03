{{-- Notificações ---------------------------------------------------- --}}
@php $aparelhos = auth()->user()->pushSubscriptions()->count(); @endphp
<section class="card p-5" data-notificacoes>
    <p class="text-sm font-semibold text-slate-900 dark:text-white">Notificações</p>
    <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">
        O sino do app está sempre ativo. Escolha por onde mais receber os avisos de vencimento de conta, fatura de cartão, consultas, lembretes, status de importação de PDF e, se você for consultor ou corretor, datas importantes da carteira.
    </p>

    <div class="mt-3 space-y-4">
        <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
            <input type="checkbox" wire:model.live="notifyEmail" class="rounded border-slate-300 dark:border-slate-600 text-brand-700 dark:text-brand-400 focus:ring-brand-500">
            E-mail
        </label>

        {{-- O estado é o do aparelho de verdade (resources/js/push.js), nunca um interruptor que só parece ligado. --}}
        <div x-data="pushConta" wire:ignore.self class="space-y-3 border-t border-slate-100 pt-4 dark:border-white/10" data-push-aparelho>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm font-medium text-slate-800 dark:text-slate-200">Avisos neste aparelho (push)</p>
                <span x-show="state === 'ativo'" x-cloak class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-900 dark:bg-emerald-500/15 dark:text-emerald-300">Recebendo avisos</span>
                <span x-show="state === 'desligado'" x-cloak class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-900 dark:bg-amber-500/15 dark:text-amber-300">Desligado neste aparelho</span>
                <span x-show="state === 'bloqueado'" x-cloak class="rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-900 dark:bg-red-500/15 dark:text-red-300">Bloqueado no navegador</span>
                <span x-show="state === 'precisa-instalar'" x-cloak class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-900 dark:bg-amber-500/15 dark:text-amber-300">Precisa instalar na tela inicial</span>
                <span x-show="state === 'sem-suporte'" x-cloak class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700 dark:bg-white/10 dark:text-slate-300">Este navegador não recebe avisos</span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" x-show="state === 'desligado'" x-cloak x-on:click="enable()" x-bind:disabled="busy" class="btn-primary px-3 py-1.5 text-sm">Ativar avisos neste aparelho</button>
                <x-acao x-show="state === 'ativo'" x-cloak icone="enviar" x-on:click="test()" x-bind:disabled="busy">Enviar um aviso de teste</x-acao>
                <x-acao x-show="state === 'ativo'" x-cloak tipo="remover" icone="x" x-on:click="disable()" x-bind:disabled="busy">Desativar neste aparelho</x-acao>
                <x-acao x-show="state === 'bloqueado'" x-cloak icone="certo" x-on:click="refresh()">Já liberei, verificar</x-acao>
            </div>

            <p x-show="state === 'bloqueado'" x-cloak class="text-xs text-slate-500 dark:text-slate-400">Você negou a permissão antes. No Chrome, toque no cadeado ao lado do endereço, depois em Permissões e Notificações. No iPhone, abra Ajustes, Notificações e Cerne.</p>
            <p x-show="state === 'precisa-instalar'" x-cloak class="text-xs text-slate-500 dark:text-slate-400">No iPhone, o aviso só chega com o Cerne na tela inicial: toque em Compartilhar, escolha Adicionar à Tela de Início e abra o Cerne por lá.</p>
            <p x-show="state === 'sem-suporte'" x-cloak class="text-xs text-slate-500 dark:text-slate-400">Abra o Cerne no Chrome, no Safari ou no Edge para receber avisos neste aparelho.</p>
            <p x-show="phase === 'enviado' && ! received && ! waitedLong" x-cloak class="text-sm text-emerald-800 dark:text-emerald-300" data-push-teste-enviado>Aviso de teste enviado. Olhe a tela deste aparelho: ele leva alguns segundos para aparecer.</p>
            <p x-show="phase === 'enviado' && received" x-cloak class="text-sm text-emerald-800 dark:text-emerald-300" data-push-recebido>O navegador deste aparelho recebeu o aviso. Se ele não apareceu na tela, é o sistema que o está escondendo: confira o Não perturbe, o Foco do Windows e as notificações do navegador nos ajustes do sistema. No Android, segure a notificação e ponha a importância em Alta para ela aparecer na tela e tocar.</p>
            <p x-show="phase === 'enviado' && ! received && waitedLong" x-cloak class="text-sm text-amber-800 dark:text-amber-300" data-push-sem-recebimento>O navegador ainda não confirmou que recebeu o aviso. Confira se este aparelho está com internet e com o navegador aberto, e envie outro teste.</p>
            <p x-show="message" x-cloak x-text="message" class="text-sm text-red-700 dark:text-red-400"></p>

            <p class="text-xs text-slate-400">Aparelhos da conta recebendo: <span data-push-aparelhos>{{ $aparelhos }}</span>.</p>
        </div>
    </div>
    <p class="mt-3 text-xs text-slate-400">Cada marca vale na hora, sem botão de salvar. Os avisos de rotina, como vencimentos e lembretes, chegam entre 8h e 21h; o sino já tem tudo desde a madrugada.</p>
</section>
