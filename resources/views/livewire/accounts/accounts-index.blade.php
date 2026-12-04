@use('App\Support\Money')
@use('App\Enums\AccountType')
@use('App\Enums\CardBrand')

<div class="space-y-8">

    {{-- Compartilhada pelos dois campos "Banco" (conta e cartão) abaixo. --}}
    <datalist id="known-banks">
        @foreach ($knownBanks as $banco)
            <option value="{{ $banco }}"></option>
        @endforeach
    </datalist>

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Contas &amp; Cartões</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Saldos e faturas em aberto.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button wire:click="toggleAccountForm" class="btn-secondary px-3 py-1.5">+ Conta</button>
            <button wire:click="toggleCardForm" class="btn-primary px-3 py-1.5">+ Cartão</button>
        </div>
    </div>

    {{-- Casal / cada membro — só quando há algo marcado como oculto ---- --}}
    @if ($showPrivacyTabs)
        <x-privacy-tabs :members="$privacyMembers" :view-as="$viewAs" />
    @endif

    {{-- Nova/editar conta -------------------------------------------------- --}}
    <x-modal wire-model="showAccountForm">
        <form wire:submit="saveAccount" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingAccountId ? 'Editar conta' : 'Nova conta' }}</h2>
                <button type="button" wire:click="toggleAccountForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <div class="grid gap-4 @sm:grid-cols-2 @lg:grid-cols-3">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Banco</label>
                    <input type="text" wire:model.live.blur="accountBankName" list="known-banks" class="input mt-1.5" placeholder="Ex.: Itaú">
                    @error('accountBankName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Escolhendo um banco conhecido, a cor abaixo já vem preenchida.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Tipo</label>
                    <select wire:model="accountType" class="select mt-1.5 w-full">
                        @foreach (AccountType::options() as $valor => $rotulo)
                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Saldo atual</label>
                    <input type="number" step="0.01" wire:model.live.blur="accountBalance" class="input mt-1.5" placeholder="0,00">
                    @error('accountBalance') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Saldo de hoje. Depois, lançamentos que usam esta conta somam ou subtraem dele.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Agência (opcional)</label>
                    <input type="text" wire:model="accountAgency" class="input mt-1.5">
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Número da conta (opcional)</label>
                    <input type="text" wire:model="accountNumber" class="input mt-1.5">
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Membro</label>
                    <select wire:model.live="accountMemberId" class="select mt-1.5 w-full">
                        <option value="">Selecione</option>
                        @foreach ($members as $membro)
                            <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                        @endforeach
                    </select>
                    @error('accountMemberId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Conjunta ou não, toda conta precisa de um dono. Escolha quem a movimenta.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Cor</label>
                    <input type="color" wire:model="accountColor" class="mt-1.5 h-10 w-full rounded-xl ring-1 ring-slate-200 dark:ring-slate-700">
                </div>

                <div class="flex items-center gap-2 pt-5">
                    <input type="checkbox" wire:model.live="accountIsJoint" id="accountIsJoint" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    <label for="accountIsJoint" class="text-sm text-slate-600 dark:text-slate-400">Conta conjunta</label>
                </div>

                @unless ($accountIsJoint)
                    <div class="flex items-center gap-2 pt-5">
                        <input type="checkbox" wire:model.live="accountVisibleToPartner" id="accountVisibleToPartner" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <label for="accountVisibleToPartner" class="text-sm text-slate-600 dark:text-slate-400">Visível para o cônjuge</label>
                    </div>

                    @if ($accountVisibleToPartner)
                        <div class="flex items-center gap-2 pt-5">
                            <input type="checkbox" wire:model.live="accountIncludedInConsolidated" id="accountIncludedInConsolidated" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                            <label for="accountIncludedInConsolidated" class="text-sm text-slate-600 dark:text-slate-400">Entra no consolidado</label>
                        </div>
                        <p class="text-xs text-slate-400 @sm:col-span-2 @lg:col-span-3">Soma o saldo desta conta no total consolidado e no painel.</p>
                    @endif
                @else
                    <p class="self-end pb-2 text-xs text-slate-400">Conjunta é sempre visível e entra no consolidado.</p>
                @endunless

                <div class="@sm:col-span-2 @lg:col-span-3">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Notas (opcional)</label>
                    <textarea wire:model="accountNotes" rows="2" class="input mt-1.5"></textarea>
                </div>
            </div>

            <x-form-consequence :lines="$accountConsequence" />
            <x-form-errors />

            <div class="flex justify-end">
                <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">
                    {{ $editingAccountId ? 'Salvar alterações' : 'Salvar conta' }}
                </button>
            </div>
        </form>
    </x-modal>

    {{-- Novo/editar cartão --------------------------------------------------- --}}
    <x-modal wire-model="showCardForm">
        <form wire:submit="saveCard" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingCardId ? 'Editar cartão' : 'Novo cartão' }}</h2>
                <button type="button" wire:click="toggleCardForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <div class="grid gap-4 @sm:grid-cols-2 @lg:grid-cols-3">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Nome do cartão</label>
                    <input type="text" wire:model="cardName" class="input mt-1.5" placeholder="Ex.: Nubank Roxinho">
                    @error('cardName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Banco / emissor</label>
                    <input type="text" wire:model.live.blur="cardBankName" list="known-banks" class="input mt-1.5" placeholder="Ex.: Nubank">
                    @error('cardBankName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Escolhendo um banco conhecido, a cor abaixo já vem preenchida.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Bandeira</label>
                    <select wire:model="cardBrand" class="select mt-1.5 w-full">
                        @foreach (CardBrand::options() as $valor => $rotulo)
                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Limite</label>
                    <input type="number" step="0.01" min="0.01" wire:model="cardLimit" class="input mt-1.5" placeholder="0,00">
                    @error('cardLimit') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Informativo. O Cerne não bloqueia compras acima do limite.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Dia de fechamento</label>
                    <input type="number" min="1" max="31" wire:model.live.blur="cardClosingDay" class="input mt-1.5">
                    @error('cardClosingDay') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Compras até este dia entram na fatura do mês. Depois, na fatura seguinte.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Dia de vencimento</label>
                    <input type="number" min="1" max="31" wire:model.live.blur="cardDueDay" class="input mt-1.5">
                    @error('cardDueDay') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Se for igual ou menor que o fechamento, a fatura vence no mês seguinte.</p>
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Últimos 4 dígitos (opcional)</label>
                    <input type="text" maxlength="4" wire:model="cardLastFour" class="input mt-1.5" placeholder="0000">
                    @error('cardLastFour') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Membro</label>
                    <select wire:model.live="cardMemberId" class="select mt-1.5 w-full">
                        <option value="">Selecione</option>
                        @foreach ($members as $membro)
                            <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                        @endforeach
                    </select>
                    @error('cardMemberId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Cor</label>
                    <input type="color" wire:model="cardColor" class="mt-1.5 h-10 w-full rounded-xl ring-1 ring-slate-200 dark:ring-slate-700">
                </div>

                <div class="flex items-center gap-2 pt-5">
                    <input type="checkbox" wire:model.live="cardIsJoint" id="cardIsJoint" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    <label for="cardIsJoint" class="text-sm text-slate-600 dark:text-slate-400">Cartão conjunto</label>
                </div>

                @unless ($cardIsJoint)
                    <div class="flex items-center gap-2 pt-5">
                        <input type="checkbox" wire:model.live="cardVisibleToPartner" id="cardVisibleToPartner" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <label for="cardVisibleToPartner" class="text-sm text-slate-600 dark:text-slate-400">Visível para o cônjuge</label>
                    </div>
                @else
                    <p class="self-end pb-2 text-xs text-slate-400">Conjunto é sempre visível para os dois.</p>
                @endunless
            </div>

            <x-form-consequence :lines="$cardConsequence" />
            <x-form-errors />

            <div class="flex justify-end">
                <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">
                    {{ $editingCardId ? 'Salvar alterações' : 'Salvar cartão' }}
                </button>
            </div>
        </form>
    </x-modal>

    {{-- Totais ------------------------------------------------------- --}}
    <div class="grid gap-4 sm:grid-cols-2">
        <div class="card p-5">
            <p class="eyebrow">Saldo em contas</p>
            <p class="figure mt-2 text-2xl font-medium text-brand-800 dark:text-brand-300">{{ Money::format($totalBalance) }}</p>
            <p class="mt-1 text-xs text-slate-400">Apenas contas incluídas no consolidado.</p>
        </div>

        <div class="card p-5">
            <p class="eyebrow">Faturas em aberto</p>
            <p class="figure mt-2 text-2xl font-medium text-amber-700 dark:text-amber-400">{{ Money::format($totalCardDebt) }}</p>
            <p class="mt-1 text-xs text-slate-400">Soma das faturas ainda não pagas.</p>
        </div>
    </div>

    {{-- Contas -------------------------------------------------------- --}}
    <section>
        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Contas bancárias</h2>

        @if ($accounts->isEmpty())
            <div class="mt-3 rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-10 text-center">
                <p class="text-sm text-slate-500 dark:text-slate-400">Nenhuma conta cadastrada.</p>
            </div>
        @else
            <ul class="mt-3 card divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($accounts as $account)
                    <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                        <div class="flex min-w-0 items-center gap-3">
                            <x-bank-badge :initials="$account->bankInitials()" :color="$account->color_hex ?? '#0F766E'" />
                            <div class="min-w-0">
                                <a href="{{ route('accounts.statement', $account) }}" class="block truncate text-sm font-medium text-slate-800 hover:underline dark:text-slate-200">{{ $account->bank_name }}</a>
                                <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                    {{ $account->account_type->label() }}
                                    @if ($account->member) · {{ $account->member->name }} @endif
                                </p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 sm:shrink-0 sm:justify-end">
                            @if ($account->is_joint)
                                <span class="rounded-full bg-brand-100 dark:bg-brand-500/20 px-2.5 py-0.5 text-xs text-brand-900 dark:text-brand-100">Conjunta</span>
                            @elseif (! $account->visible_to_partner)
                                <span class="rounded-full bg-slate-100 dark:bg-slate-700 px-2.5 py-0.5 text-xs text-slate-600 dark:text-slate-300">Privada</span>
                            @endif

                            <span class="text-sm font-semibold tabular-nums {{ (float) $account->current_balance < 0 ? 'text-red-700 dark:text-red-400' : 'text-slate-800 dark:text-slate-200' }}">
                                {{ Money::format($account->current_balance) }}
                            </span>

                            @if ($confirmingDeleteAccountId === $account->id)
                                <span class="text-xs text-slate-500 dark:text-slate-400">Confirma?</span>
                                <x-acao tipo="remover" icone="certo" wire:click="deleteAccount('{{ $account->id }}')">Sim</x-acao>
                                <x-acao icone="x" wire:click="cancelDeleteAccount">Não</x-acao>
                            @else
                                <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                                    <button type="button" @click="open = !open" class="btn-ghost px-2 py-1.5" aria-label="Mais ações">
                                        <x-nav-icon name="dots" class="h-4 w-4" />
                                    </button>
                                    <div
                                        x-show="open" x-transition x-cloak @click="open = false"
                                        class="absolute right-0 z-10 mt-1 w-36 overflow-hidden rounded-xl bg-white py-1 shadow-card ring-1 ring-brand-950/5 dark:bg-slate-800 dark:ring-white/10"
                                    >
                                        <a href="{{ route('accounts.statement', $account) }}" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700" data-ver-extrato>Ver extrato</a>
                                        <button wire:click="editAccount('{{ $account->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700">Editar</button>
                                        <button wire:click="confirmDeleteAccount('{{ $account->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">
                                            {{ $account->hasActivity() ? 'Desativar' : 'Excluir' }}
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($inactiveAccounts->isNotEmpty())
            <div class="mt-3">
                <p class="text-xs text-slate-400">Desativadas ({{ $inactiveAccounts->count() }})</p>
                <ul class="mt-2 card divide-y divide-slate-100 dark:divide-white/10 opacity-60">
                    @foreach ($inactiveAccounts as $account)
                        <li class="flex items-center justify-between gap-4 px-5 py-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm text-slate-600 dark:text-slate-300">{{ $account->bank_name }}</p>
                                <p class="truncate text-xs text-slate-400">{{ $account->account_type->label() }}</p>
                            </div>
                            <x-acao tipo="confirmar" icone="iniciar" wire:click="reactivateAccount('{{ $account->id }}')">Reativar</x-acao>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    {{-- Cartões ------------------------------------------------------- --}}
    <section>
        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Cartões de crédito</h2>

        @if ($cards->isEmpty())
            <div class="mt-3 rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-10 text-center">
                <p class="text-sm text-slate-500 dark:text-slate-400">Nenhum cartão cadastrado.</p>
            </div>
        @else
            <ul class="mt-3 grid items-start gap-3 md:grid-cols-2" data-cartoes>
                @foreach ($cards as $card)
                    @php
                        $invoice = $currentInvoices->get($card->id);
                        $usado = (string) ($cardUsed[$card->id] ?? '0');
                        $limite = (string) $card->credit_limit;
                        $temLimite = bccomp($limite, '0', 2) > 0;
                        $pctUso = $temLimite ? min(100, ((float) $usado / (float) $limite) * 100) : 0;
                        $corUso = $pctUso >= 90 ? 'bg-red-600 dark:bg-red-400' : ($pctUso >= 70 ? 'bg-amber-500 dark:bg-amber-400' : 'bg-brand-700 dark:bg-brand-400');
                    @endphp
                    <li class="card" data-cartao="{{ $card->id }}">
                        <div class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                            <div class="flex min-w-0 items-center gap-3">
                                <x-bank-badge :initials="$card->bankInitials()" :color="$card->color_hex ?? '#B45309'" />
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-slate-800 dark:text-slate-200">{{ $card->displayName() }}</p>
                                    <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                        {{ $card->card_brand->label() }} · fecha dia {{ $card->closing_day }} · vence dia {{ $card->due_day }}
                                        @if ($card->member) · {{ $card->member->name }} @endif
                                    </p>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-3 sm:shrink-0 sm:justify-end">
                                <div class="sm:text-right">
                                    @if ($invoice)
                                        <p class="text-sm font-semibold tabular-nums text-slate-800 dark:text-slate-200">
                                            {{ Money::format($invoice->total_amount) }}
                                        </p>
                                        <p class="text-xs text-slate-500 dark:text-slate-400">
                                            {{ $invoice->status->label() }} · vence {{ $invoice->due_date->format('d/m') }}
                                        </p>
                                    @else
                                        <p class="text-xs text-slate-400">Sem fatura aberta</p>
                                    @endif
                                </div>

                                @if ($confirmingDeleteCardId === $card->id)
                                    <span class="text-xs text-slate-500 dark:text-slate-400">Confirma?</span>
                                    <x-acao tipo="remover" icone="certo" wire:click="deleteCard('{{ $card->id }}')">Sim</x-acao>
                                    <x-acao icone="x" wire:click="cancelDeleteCard">Não</x-acao>
                                @else
                                    <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                                        <button type="button" @click="open = !open" class="btn-ghost px-2 py-1.5" aria-label="Mais ações">
                                            <x-nav-icon name="dots" class="h-4 w-4" />
                                        </button>
                                        <div
                                            x-show="open" x-transition x-cloak @click="open = false"
                                            class="absolute right-0 z-10 mt-1 w-36 overflow-hidden rounded-xl bg-white py-1 shadow-card ring-1 ring-brand-950/5 dark:bg-slate-800 dark:ring-white/10"
                                        >
                                            <button wire:click="editCard('{{ $card->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700">Editar</button>
                                            <button wire:click="confirmDeleteCard('{{ $card->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">
                                                {{ $card->hasActivity() ? 'Desativar' : 'Excluir' }}
                                            </button>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </div>

                        {{-- Limite: quanto já foi usado pelas faturas em aberto e quanto resta --}}
                        <div class="px-5 pb-4" data-cartao-limite>
                            @if ($temLimite)
                                <div class="grid grid-cols-3 gap-2 text-xs">
                                    <div><p class="text-slate-500 dark:text-slate-400">Limite</p><p class="figure text-sm text-slate-800 dark:text-slate-200">{{ Money::format($limite) }}</p></div>
                                    <div class="text-center"><p class="text-slate-500 dark:text-slate-400">Em aberto</p><p class="figure text-sm text-slate-800 dark:text-slate-200">{{ Money::format($usado) }}</p></div>
                                    <div class="text-right"><p class="text-slate-500 dark:text-slate-400">Disponível</p><p class="figure text-sm {{ bccomp($limite, $usado, 2) < 0 ? 'text-red-700 dark:text-red-400' : 'text-emerald-700 dark:text-emerald-400' }}">{{ Money::format(bcsub($limite, $usado, 2)) }}</p></div>
                                </div>
                                <x-barra-progresso class="mt-2" :progresso="$pctUso" :cor="$corUso" />
                                <p class="mt-1.5 text-right text-xs text-slate-400">{{ number_format($pctUso, 0, ',', '.') }}% do limite usado</p>
                            @else
                                <p class="text-xs text-slate-400">Informe o limite do cartão (em Editar) para acompanhar quanto ainda resta.</p>
                            @endif
                        </div>

                        @php $verFatura = $invoice ?? $latestInvoices->get($card->id); @endphp
                        @if ($verFatura)
                            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 border-t border-slate-100 dark:border-white/10 px-5 py-3">
                                <a href="{{ route('invoices.show', $verFatura) }}" class="text-sm text-brand-800 dark:text-brand-300 hover:underline" data-ver-fatura>
                                    Ver fatura de {{ $verFatura->competenceLabel() }} →
                                </a>
                                <span class="text-xs text-slate-400">As anteriores e as futuras estão na própria fatura.</span>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if (! $cards->isEmpty())
            @php $limiteTotal = Money::sum($cards->pluck('credit_limit')); @endphp
            <div class="mt-3 flex flex-wrap items-center justify-center gap-x-6 gap-y-1 rounded-2xl bg-white px-4 py-3 text-sm shadow-card ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-white/10" data-cartoes-resumo>
                <span class="text-slate-500 dark:text-slate-400">Limite disponível <strong class="figure ml-1 font-semibold text-emerald-700 dark:text-emerald-400">{{ Money::format(bcsub($limiteTotal, Money::sum($cards->map(fn ($c) => $cardUsed[$c->id] ?? 0)), 2)) }}</strong></span>
                <span class="text-slate-500 dark:text-slate-400">Compras no mês <strong class="figure ml-1 font-semibold text-slate-800 dark:text-slate-200">{{ Money::format($cardMonthSpend) }}</strong></span>
                <span class="text-slate-500 dark:text-slate-400">Total de faturas <strong class="figure ml-1 font-semibold text-amber-700 dark:text-amber-400">{{ Money::format($totalCardDebt) }}</strong></span>
            </div>
        @endif

        @if ($inactiveCards->isNotEmpty())
            <div class="mt-3">
                <p class="text-xs text-slate-400">Desativados ({{ $inactiveCards->count() }})</p>
                <ul class="mt-2 card divide-y divide-slate-100 dark:divide-white/10 opacity-60">
                    @foreach ($inactiveCards as $card)
                        <li class="flex items-center justify-between gap-4 px-5 py-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm text-slate-600 dark:text-slate-300">{{ $card->displayName() }}</p>
                                <p class="truncate text-xs text-slate-400">{{ $card->card_brand->label() }}</p>
                            </div>
                            <x-acao tipo="confirmar" icone="iniciar" wire:click="reactivateCard('{{ $card->id }}')">Reativar</x-acao>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

</div>
