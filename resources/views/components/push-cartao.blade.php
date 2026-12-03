{{--
    Cartão de ativação do push, no alto da Visão geral. Só aparece enquanto ESTE aparelho não recebe avisos (o estado vem do navegador:
    resources/js/push.js). Quem se passa por outra pessoa não vê: o aparelho é do administrador. "Agora não" volta em 14 dias e "Não quero" não volta,
    só neste aparelho.
--}}
@auth
    @unless (session()->has('impersonator_id'))
        <section x-data="pushCartao" x-cloak x-show="visible" wire:ignore data-push-cartao class="rounded-2xl border border-sky-300 bg-sky-50 p-5 dark:border-sky-500/40 dark:bg-sky-500/10">

            <p x-show="confirmed" class="text-sm font-medium text-emerald-800 dark:text-emerald-300" data-push-pronto>Pronto: este aparelho recebe os avisos do Cerne.</p>

            {{-- Pode ativar --}}
            <div x-show="! confirmed && phase === 'inicio' && state === 'desligado'" class="space-y-3">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">Receba os avisos neste aparelho</h2>
                <p class="text-sm text-slate-600 dark:text-slate-300">Contas a vencer, consultas e lembretes chegam mesmo com o app fechado. Os avisos de rotina chegam entre 8h e 21h.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" class="btn-primary px-3 py-1.5 text-sm" x-on:click="enable()" x-bind:disabled="busy">Ativar avisos neste aparelho</button>
                    <x-acao icone="x" x-on:click="later()">Agora não</x-acao>
                    <x-acao icone="x" x-on:click="never()">Não quero</x-acao>
                </div>
            </div>

            {{-- iPhone fora da tela inicial --}}
            <div x-show="! confirmed && phase === 'inicio' && state === 'precisa-instalar'" class="space-y-3">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">Receba os avisos no iPhone</h2>
                <p class="text-sm text-slate-600 dark:text-slate-300">No iPhone, o aviso só chega com o Cerne na tela inicial. Leva menos de um minuto.</p>
                <ol class="list-decimal space-y-1.5 pl-5 text-sm text-slate-700 dark:text-slate-200">
                    <li>Toque em Compartilhar (o quadrado com a seta para cima) na barra do Safari.</li>
                    <li>Escolha <strong>Adicionar à Tela de Início</strong>.</li>
                    <li>Abra o Cerne pelo ícone novo e volte a este cartão para ativar.</li>
                </ol>
                <div class="flex flex-wrap items-center gap-2">
                    <x-acao icone="x" x-on:click="later()">Agora não</x-acao>
                    <x-acao icone="x" x-on:click="never()">Não quero</x-acao>
                </div>
            </div>

            {{-- Negado no navegador --}}
            <div x-show="! confirmed && phase === 'inicio' && state === 'bloqueado'" class="space-y-3">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">Os avisos estão bloqueados neste navegador</h2>
                <p class="text-sm text-slate-600 dark:text-slate-300">Você negou a permissão antes. Para receber, libere nas configurações: no Chrome, toque no cadeado ao lado do endereço, depois em Permissões e Notificações. No iPhone, abra Ajustes, Notificações e Cerne.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-acao icone="certo" x-on:click="refresh()">Já liberei, verificar</x-acao>
                    <x-acao icone="x" x-on:click="later()">Agora não</x-acao>
                </div>
            </div>

            {{-- Ativou: falta conferir --}}
            <div x-show="phase === 'conferir'" class="space-y-3">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">Falta só conferir se o aviso chega</h2>
                <p class="text-sm text-slate-600 dark:text-slate-300">Os avisos estão ativados neste aparelho. Mande um aviso de teste e veja se ele aparece na tela deste aparelho.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" class="btn-primary px-3 py-1.5 text-sm" x-on:click="test()" x-bind:disabled="busy">Enviar um aviso de teste</button>
                    <x-acao icone="x" x-on:click="notNow()">Conferir depois</x-acao>
                </div>
            </div>

            <div x-show="phase === 'enviado'" class="space-y-3">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">Aviso de teste enviado</h2>
                <p x-show="! received && ! waitedLong" class="text-sm text-slate-600 dark:text-slate-300">Olhe a tela deste aparelho. Ele leva alguns segundos para aparecer.</p>
                <p x-show="received" x-cloak class="text-sm text-emerald-800 dark:text-emerald-300" data-push-recebido>O navegador deste aparelho recebeu o aviso. Se ele não apareceu na tela, é o sistema que o está escondendo: toque em Não chegou para ver onde conferir.</p>
                <p x-show="! received && waitedLong" x-cloak class="text-sm text-amber-800 dark:text-amber-300" data-push-sem-recebimento>O navegador ainda não confirmou que recebeu o aviso. Confira se este aparelho está com internet e com o navegador aberto, e envie outro teste.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-acao tipo="confirmar" x-on:click="arrived()">Chegou</x-acao>
                    <x-acao tipo="desfazer" icone="x" x-on:click="phase = 'nao-chegou'">Não chegou</x-acao>
                </div>
            </div>

            <div x-show="phase === 'nao-chegou'" class="space-y-3">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">O que costuma impedir o aviso de aparecer</h2>
                <ul class="list-disc space-y-1 pl-5 text-sm text-slate-700 dark:text-slate-200">
                    <li>O modo Não perturbe, ou o Foco do Windows, está ligado.</li>
                    <li>As notificações do navegador estão desligadas nos ajustes do sistema (no Windows: Configurações, Sistema, Notificações; no celular: Ajustes, Notificações).</li>
                    <li>No Android, o aviso entrou mudo na bandeja: segure a notificação, toque em Configurações e ponha a importância em Alta ou Urgente para ele aparecer na tela e tocar.</li>
                    <li>A economia de bateria está barrando o navegador em segundo plano.</li>
                </ul>
                <div class="flex flex-wrap items-center gap-2">
                    <x-acao icone="enviar" x-on:click="test()">Enviar outro teste</x-acao>
                    <x-acao icone="x" x-on:click="notNow()">Fechar</x-acao>
                </div>
            </div>

            <p x-show="message" x-text="message" class="mt-3 text-sm text-red-700 dark:text-red-400" data-push-mensagem></p>
        </section>
    @endunless
@endauth
