@use('App\Support\Money')
@use('App\Enums\FixedBillPaymentStatus')
@use('App\Enums\RecurringIncomeStatus')
@use('App\Enums\RecurrenceType')
@use('App\Enums\Necessity')

<div class="space-y-6">

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Contas fixas</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400 first-letter:uppercase">{{ $periodLabel }}</p>
        </div>

        <div class="flex items-center gap-1">
            <button wire:click="previousMonth" class="btn-secondary px-3 py-1.5">←</button>
            <button wire:click="nextMonth" class="btn-secondary px-3 py-1.5">→</button>
        </div>
    </div>

    {{-- Abas ------------------------------------------------------------ --}}
    <div class="flex items-center gap-1 border-b border-slate-200 dark:border-white/10">
        <button
            wire:click="setTab('despesas')"
            @class(['px-3 py-2 text-sm font-medium border-b-2 -mb-px', 'border-brand-700 text-brand-800 dark:border-brand-400 dark:text-brand-300' => $tab === 'despesas', 'border-transparent text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200' => $tab !== 'despesas'])
        >
            Despesas fixas
        </button>
        <button
            wire:click="setTab('receitas')"
            @class(['px-3 py-2 text-sm font-medium border-b-2 -mb-px', 'border-brand-700 text-brand-800 dark:border-brand-400 dark:text-brand-300' => $tab === 'receitas', 'border-transparent text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200' => $tab !== 'receitas'])
        >
            Receitas recorrentes
        </button>
    </div>

    {{-- Casal / cada membro — só quando há algo marcado como oculto ---- --}}
    @if ($showPrivacyTabs)
        <x-privacy-tabs :members="$privacyMembers" :view-as="$viewAs" />
    @endif

    {{-- Despesas fixas ---------------------------------------------------- --}}
    @if ($tab === 'despesas')
        <div class="flex justify-end">
            <button wire:click="toggleBillForm" class="btn-primary px-3 py-1.5">+ Conta fixa</button>
        </div>

        @if (session('reconcile_status'))
            <p class="rounded-xl bg-brand-50 px-3 py-2 text-sm text-brand-900 ring-1 ring-brand-200 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20" data-reconcile-status>{{ session('reconcile_status') }}</p>
        @endif

        {{-- Conciliar: conta em aberto que o extrato já pagou --}}
        @if (count($sugestoes) > 0)
            <div class="card space-y-3 p-5" data-reconcile-panel>
                <div>
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Contas que parecem já pagas pelo extrato</h2>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                        O Cerne achou lançamentos deste mês que batem com contas ainda em aberto. Conciliar marca a conta como paga, ligada ao lançamento: não cria despesa nova nem mexe no saldo.
                        Não use "Pagar" nessas contas, senão o valor é contado duas vezes.
                    </p>
                </div>
                <ul class="divide-y divide-slate-100 dark:divide-white/10">
                    @foreach ($sugestoes as $sugestao)
                        <li class="py-2" wire:key="conciliar-{{ $sugestao['payment']->id }}" data-reconcile-row="{{ $sugestao['payment']->id }}">
                            <label class="flex cursor-pointer items-start gap-3">
                                <input type="checkbox" wire:model.live="reconcileSelection" value="{{ $sugestao['payment']->id }}" class="mt-1 h-4 w-4 shrink-0 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                                <span class="min-w-0 text-sm">
                                    <span class="block font-medium text-slate-800 dark:text-slate-200">{{ $sugestao['payment']->fixedBill->name }} <span class="text-xs font-normal text-slate-500 dark:text-slate-400">· vence {{ $sugestao['payment']->due_date->format('d/m') }} · {{ Money::format($sugestao['payment']->effectiveAmount()) }}</span></span>
                                    <span class="block truncate text-xs text-slate-500 dark:text-slate-400">
                                        lançamento "{{ $sugestao['expense']->description }}" de {{ $sugestao['expense']->expense_date->format('d/m') }}, {{ Money::format(ltrim((string) $sugestao['expense']->amount, '-')) }}
                                        ({{ $sugestao['basis'] === 'rule' ? 'reconhecido pela regra de categorização' : 'o nome da conta aparece na descrição' }})
                                    </span>
                                </span>
                            </label>
                        </li>
                    @endforeach
                </ul>
                <x-form-consequence :lines="$linhasConciliar" />
                <div class="flex justify-end">
                    <button type="button" wire:click="reconcileSelected" wire:loading.attr="disabled" class="btn-primary px-4 py-2 text-sm" data-reconcile-submit @disabled(count($reconcileSelection) === 0)>Conciliar marcadas</button>
                </div>
            </div>
        @endif

        <x-modal wire-model="showBillForm">
            <form wire:submit="saveBill" class="space-y-4">
                <div class="flex items-baseline justify-between">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingBillId ? 'Editar conta fixa' : 'Nova conta fixa' }}</h2>
                    <button type="button" wire:click="toggleBillForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
                </div>

                <div class="grid gap-4 @sm:grid-cols-2 @lg:grid-cols-3">
                    <div class="@lg:col-span-2">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Nome</label>
                        <input type="text" wire:model="billName" class="input mt-1.5" placeholder="Ex.: Aluguel">
                        @error('billName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor {{ $billIsVariable ? '(estimado)' : '' }}</label>
                        <input type="number" step="0.01" min="0.01" wire:model.live.blur="billAmount" class="input mt-1.5" placeholder="0,00">
                        @error('billAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        @if ($billIsVariable)
                            <p class="mt-1 text-xs text-slate-400">Ao pagar, você informa o valor real. Este é só uma estimativa.</p>
                        @endif
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Recorrência</label>
                        <select wire:model.live="billRecurrence" class="select mt-1.5 w-full">
                            @foreach (RecurrenceType::options() as $valor => $rotulo)
                                <option value="{{ $valor }}">{{ $rotulo }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($billRecurrence === 'every_months' || $billRecurrence === 'every_days')
                        <div wire:key="bill-field-interval">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">{{ $billRecurrence === 'every_days' ? 'Repete a cada quantos dias' : 'Repete a cada quantos meses' }}</label>
                            <input type="number" min="2" max="{{ $billRecurrence === 'every_days' ? 365 : 60 }}" wire:model.live.blur="billIntervalCount" class="input mt-1.5" placeholder="{{ $billRecurrence === 'every_days' ? 'Ex.: 45' : 'Ex.: 8' }}" data-bill-interval>
                            @error('billIntervalCount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    @if ($billRecurrence === 'weekly')
                        <div wire:key="bill-field-due-weekday">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Dia da semana</label>
                            <select wire:model.live="billDueWeekday" class="select mt-1.5 w-full">
                                <option value="">Selecione</option>
                                <option value="0">Domingo</option>
                                <option value="1">Segunda</option>
                                <option value="2">Terça</option>
                                <option value="3">Quarta</option>
                                <option value="4">Quinta</option>
                                <option value="5">Sexta</option>
                                <option value="6">Sábado</option>
                            </select>
                            @error('billDueWeekday') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                    @elseif ($billRecurrence === 'every_days')
                        <div wire:key="bill-field-first-due">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Primeiro vencimento</label>
                            <input type="date" wire:model.live="billFirstDue" class="input mt-1.5" data-bill-first-due>
                            @error('billFirstDue') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-slate-400">As próximas datas contam daqui, de {{ $billIntervalCount !== '' ? $billIntervalCount : 'N' }} em {{ $billIntervalCount !== '' ? $billIntervalCount : 'N' }} dias.</p>
                        </div>
                    @else
                        @if ($billRecurrence === 'annual')
                            <div wire:key="bill-field-due-month">
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Mês</label>
                                <select wire:model.live="billDueMonth" class="select mt-1.5 w-full">
                                    <option value="">Selecione</option>
                                    @foreach (['Janeiro','Fevereiro','Março','Abril','Maio','Junho','Julho','Agosto','Setembro','Outubro','Novembro','Dezembro'] as $i => $nomeMes)
                                        <option value="{{ $i + 1 }}">{{ $nomeMes }}</option>
                                    @endforeach
                                </select>
                                @error('billDueMonth') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        @endif
                        <div wire:key="bill-field-due-day">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Dia do vencimento</label>
                            <input type="number" min="1" max="31" wire:model.live.blur="billDueDay" class="input mt-1.5" placeholder="Ex.: 5">
                            @error('billDueDay') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-slate-400">Dia 29, 30 ou 31 vale como o último dia nos meses mais curtos.</p>
                        </div>
                    @endif

                    @unless ($billRecurrence === 'every_days')
                        <div wire:key="bill-field-start-month">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Começa em</label>
                            <input type="month" wire:model.live="billStartMonth" class="input mt-1.5" data-bill-start-month>
                            @error('billStartMonth') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-slate-400">Nada aparece antes deste mês.{{ $billRecurrence === 'every_months' ? ' Os meses contam a partir dele.' : '' }}</p>
                        </div>
                    @endunless

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Necessidade</label>
                        <select wire:model.live="billNecessity" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach (Necessity::options() as $valor => $rotulo)
                                <option value="{{ $valor }}">{{ $rotulo }}</option>
                            @endforeach
                        </select>
                        @error('billNecessity') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
                        <select wire:model.live="billCategoryId" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach ($billFormCategories as $categoria)
                                <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                            @endforeach
                        </select>
                        @error('billCategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    @unless ($billNecessity === Necessity::Investment->value)
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Subcategoria</label>
                            <select wire:model="billSubcategoryId" class="select mt-1.5 w-full" @if ($billCategoryId === '') disabled @endif>
                                <option value="">Selecione</option>
                                @foreach ($billSubcategories as $sub)
                                    <option value="{{ $sub->id }}">{{ $sub->name }}</option>
                                @endforeach
                            </select>
                            @error('billSubcategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Ou crie uma subcategoria</label>
                            <input type="text" wire:model="billNewSubcategory" class="input mt-1.5" placeholder="Ex.: Terapia">
                        </div>
                    @endunless

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Membro</label>
                        <select wire:model.live="billMemberId" class="select mt-1.5 w-full">
                            <option value="">Conjunta / não informado</option>
                            @foreach ($members as $membro)
                                <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($privacyMembers->count() >= 2 && $billMemberId !== '')
                        <div class="pt-5">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" wire:model.live="billIsPrivate" id="billIsPrivate" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                                <label for="billIsPrivate" class="text-sm text-slate-600 dark:text-slate-400">Ocultar do meu cônjuge</label>
                            </div>
                            <p class="mt-1 text-xs text-slate-400">Só {{ $members->firstWhere('id', $billMemberId)?->name ?? 'o membro escolhido' }} e o consultor verão esta conta e a despesa criada ao pagar.</p>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Forma de pagamento</label>
                        <select wire:model.live="billPaymentMethod" class="select mt-1.5 w-full" data-bill-payment-method>
                            <option value="conta">Conta bancária</option>
                            <option value="cartao">Cartão de crédito</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-400">No cartão, o valor entra sozinho na fatura a cada vencimento.</p>
                    </div>

                    @if ($billPaymentMethod === 'cartao')
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Cartão</label>
                            <select wire:model.live="billCreditCardId" class="select mt-1.5 w-full" data-bill-credit-card>
                                <option value="">Escolha o cartão</option>
                                @foreach ($creditCards as $cartao)
                                    <option value="{{ $cartao->id }}">{{ $cartao->displayName() }}</option>
                                @endforeach
                            </select>
                            @error('billCreditCardId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            @if ($creditCards->isEmpty())
                                <p class="mt-1 text-xs text-slate-400">Nenhum cartão ativo. Cadastre um em Contas &amp; Cartões.</p>
                            @endif
                        </div>
                    @else
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Conta para debitar (opcional)</label>
                            <select wire:model.live="billBankAccountId" class="select mt-1.5 w-full">
                                <option value="">Nenhuma (só lembrete)</option>
                                @foreach ($bankAccounts as $conta)
                                    <option value="{{ $conta->id }}">{{ $conta->displayName() }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-slate-400">Sem conta, “Pagar” só marca como paga: nenhuma despesa é criada.</p>
                        </div>
                    @endif

                    <div class="flex items-center gap-2 pt-5">
                        <input type="checkbox" wire:model.live="billIsVariable" id="billIsVariable" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <label for="billIsVariable" class="text-sm text-slate-600 dark:text-slate-400">Valor variável (luz, água...)</label>
                    </div>

                    <div class="@sm:col-span-2 @lg:col-span-3">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Notas (opcional)</label>
                        <textarea wire:model="billNotes" rows="2" class="input mt-1.5"></textarea>
                    </div>
                </div>

                <x-form-consequence :lines="$billConsequence" />
                <x-form-errors />

                <div class="flex justify-end">
                    <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">{{ $editingBillId ? 'Salvar alterações' : 'Salvar conta fixa' }}</button>
                </div>
            </form>
        </x-modal>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="card p-5">
                <p class="eyebrow">Total do mês</p>
                <p class="figure mt-2 text-2xl font-medium text-slate-900 dark:text-white">{{ Money::format($total) }}</p>
            </div>
            <div class="card p-5">
                <p class="eyebrow">Ainda a pagar</p>
                <p class="figure mt-2 text-2xl font-medium text-amber-700 dark:text-amber-400">{{ Money::format($outstanding) }}</p>
            </div>
        </div>

        @if ($payments->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-12 text-center">
                <p class="text-sm text-slate-600 dark:text-slate-300">
                    {{ $hasBills ? 'Nenhuma conta neste mês.' : 'Nenhuma conta fixa cadastrada.' }}
                </p>
                <p class="mt-1 text-xs text-slate-400">
                    Contas fixas são as que se repetem (semanal, mensal, anual ou a cada tantos meses ou dias): aluguel, internet, plano de saúde.
                </p>
            </div>
        @else
            <ul class="card divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($payments as $pagamento)
                    @php $conta = $pagamento->fixedBill; @endphp
                    <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-slate-800 dark:text-slate-200">{{ $conta->name }}</p>
                            <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                vence {{ $pagamento->due_date->format('d/m') }}
                                @if ($conta->category) · {{ $conta->category->name }} @endif
                                @if ($conta->member) · {{ $conta->member->name }} @endif
                                @if ($conta->recurrence !== RecurrenceType::Monthly) · {{ $conta->recurrenceLabel() }} @endif
                                @if ($conta->is_variable) · valor variável @endif
                                @if ($conta->creditCard) · no cartão {{ $conta->creditCard->displayName() }} @endif
                                @if ($conta->isFromDebt()) · <a href="{{ route('debts.show', $conta->debt_id) }}" class="text-brand-800 hover:underline dark:text-brand-300" data-conta-de-divida>parcela da dívida</a> @endif
                            </p>
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-3">
                            <span @class([
                                'rounded-full px-2.5 py-0.5 text-xs font-medium',
                                'bg-brand-100 text-brand-900 dark:bg-brand-500/20 dark:text-brand-100' => $pagamento->status === FixedBillPaymentStatus::Paid,
                                'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => $pagamento->status === FixedBillPaymentStatus::Pending,
                                'bg-red-100 text-red-900 dark:bg-red-500/15 dark:text-red-300' => $pagamento->status === FixedBillPaymentStatus::Overdue,
                                'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-300' => $pagamento->status === FixedBillPaymentStatus::Skipped,
                            ])>{{ $pagamento->status->label() }}</span>

                            @if ($pagamento->status->isOutstanding())
                                @if ($conta->is_variable)
                                    <div>
                                        <input
                                            wire:model="valorPago.{{ $pagamento->id }}"
                                            type="text"
                                            placeholder="{{ Money::format($conta->amount, false) }}"
                                            class="w-28 input py-1.5 tabular-nums"
                                        >
                                        @error('valorPago.'.$pagamento->id)
                                            <p class="mt-0.5 text-xs text-red-700 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @else
                                    <span class="text-sm tabular-nums text-slate-800 dark:text-slate-200">{{ Money::format($pagamento->effectiveAmount()) }}</span>
                                @endif

                                <button wire:click="pay('{{ $pagamento->id }}')" class="btn-primary px-3 py-1.5">
                                    Pagar
                                </button>
                                {{-- Parcela de dívida não se pula aqui: ela continuaria em aberto na dívida. Consórcio tem "pulada" na própria dívida. --}}
                                @unless ($conta->isFromDebt())
                                    <x-acao tipo="cancelar" wire:click="skip('{{ $pagamento->id }}')">Pular</x-acao>
                                @endunless
                            @else
                                <span class="text-sm tabular-nums text-slate-800 dark:text-slate-200">{{ Money::format($pagamento->effectiveAmount()) }}</span>
                                @if ($pagamento->paid_at)
                                    <span class="text-xs text-slate-400">em {{ $pagamento->paid_at->format('d/m') }}</span>
                                @endif

                                @if ($pagamento->status === FixedBillPaymentStatus::Paid && $confirmingUndoId !== $pagamento->id)
                                    <x-acao tipo="desfazer" wire:click="confirmUndo('{{ $pagamento->id }}')" data-write data-desfazer-pagamento>Desfazer</x-acao>
                                @elseif ($pagamento->status === FixedBillPaymentStatus::Skipped)
                                    <x-acao tipo="desfazer" wire:click="undo('{{ $pagamento->id }}')" data-write data-reabrir-pulada>Desfazer</x-acao>
                                @endif
                            @endif

                            @if ($confirmingDeleteBillId === $conta->id)
                                <span class="text-xs text-slate-500 dark:text-slate-400">Confirma?</span>
                                <x-acao tipo="remover" icone="certo" wire:click="deleteBill('{{ $conta->id }}')">Sim</x-acao>
                                <x-acao icone="x" wire:click="cancelDeleteBill">Não</x-acao>
                            @else
                                <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                                    <button type="button" @click="open = !open" class="btn-ghost px-2 py-1.5" aria-label="Mais ações">
                                        <x-nav-icon name="dots" class="h-4 w-4" />
                                    </button>
                                    <div x-show="open" x-transition x-cloak @click="open = false" class="absolute right-0 z-10 mt-1 w-32 overflow-hidden rounded-xl bg-white py-1 shadow-card ring-1 ring-brand-950/5 dark:bg-slate-800 dark:ring-white/10">
                                        @if ($conta->isFromDebt())
                                            <a href="{{ route('debts.show', $conta->debt_id) }}" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700">Ver dívida</a>
                                            <button wire:click="confirmDeleteBill('{{ $conta->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">Tirar da lista</button>
                                        @else
                                            <button wire:click="editBill('{{ $conta->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700">Editar</button>
                                            <button wire:click="confirmDeleteBill('{{ $conta->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">Excluir</button>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        </div>
                        @if ($confirmingUndoId === $pagamento->id)
                            <div class="w-full rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/20 sm:basis-full" data-desfazer-confirmacao>
                                <p>Desfazer o pagamento de {{ $conta->name }}? {{ $this->undoText($pagamento) }}</p>
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <x-acao tipo="desfazer" icone="certo" wire:click="undo('{{ $pagamento->id }}')" data-desfazer-sim>Sim, desfazer</x-acao>
                                    <x-acao icone="x" wire:click="cancelUndo">Não</x-acao>
                                </div>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    @endif

    {{-- Receitas recorrentes ----------------------------------------------- --}}
    @if ($tab === 'receitas')
        <div class="flex justify-end">
            <button wire:click="toggleIncomeForm" class="btn-primary px-3 py-1.5">+ Receita recorrente</button>
        </div>

        <x-modal wire-model="showIncomeForm">
            <form wire:submit="saveIncome" class="space-y-4">
                <div class="flex items-baseline justify-between">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingIncomeId ? 'Editar receita recorrente' : 'Nova receita recorrente' }}</h2>
                    <button type="button" wire:click="toggleIncomeForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
                </div>

                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="lg:col-span-2">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Nome</label>
                        <input type="text" wire:model="incomeName" class="input mt-1.5" placeholder="Ex.: Salário">
                        @error('incomeName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor {{ $incomeIsVariable ? '(estimado)' : '' }}</label>
                        <input type="number" step="0.01" min="0.01" wire:model.live.blur="incomeAmount" class="input mt-1.5" placeholder="0,00">
                        @error('incomeAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        @if ($incomeIsVariable)
                            <p class="mt-1 text-xs text-slate-400">Ao receber, você informa o valor real. Este é só uma estimativa.</p>
                        @endif
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Recorrência</label>
                        <select wire:model.live="incomeRecurrence" class="select mt-1.5 w-full">
                            @foreach (RecurrenceType::basicOptions() as $valor => $rotulo)
                                <option value="{{ $valor }}">{{ $rotulo }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($incomeRecurrence === 'weekly')
                        <div wire:key="income-field-due-weekday">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Dia da semana</label>
                            <select wire:model.live="incomeDueWeekday" class="select mt-1.5 w-full">
                                <option value="">Selecione</option>
                                <option value="0">Domingo</option>
                                <option value="1">Segunda</option>
                                <option value="2">Terça</option>
                                <option value="3">Quarta</option>
                                <option value="4">Quinta</option>
                                <option value="5">Sexta</option>
                                <option value="6">Sábado</option>
                            </select>
                            @error('incomeDueWeekday') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                    @else
                        @if ($incomeRecurrence === 'annual')
                            <div wire:key="income-field-due-month">
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Mês</label>
                                <select wire:model.live="incomeDueMonth" class="select mt-1.5 w-full">
                                    <option value="">Selecione</option>
                                    @foreach (['Janeiro','Fevereiro','Março','Abril','Maio','Junho','Julho','Agosto','Setembro','Outubro','Novembro','Dezembro'] as $i => $nomeMes)
                                        <option value="{{ $i + 1 }}">{{ $nomeMes }}</option>
                                    @endforeach
                                </select>
                                @error('incomeDueMonth') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        @endif
                        <div wire:key="income-field-due-day">
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Dia do recebimento</label>
                            <input type="number" min="1" max="31" wire:model.live.blur="incomeDueDay" class="input mt-1.5" placeholder="Ex.: 5">
                            @error('incomeDueDay') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-slate-400">Dia 29, 30 ou 31 vale como o último dia nos meses mais curtos.</p>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
                        <select wire:model.live="incomeCategoryId" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach ($incomeCategories as $categoria)
                                <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                            @endforeach
                        </select>
                        @error('incomeCategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Ou crie uma categoria</label>
                        <input type="text" wire:model.live.blur="incomeNewCategory" class="input mt-1.5" maxlength="100" placeholder="Ex.: Aluguel recebido" data-nova-categoria-receita>
                        <p class="mt-1 text-xs text-slate-400">Se preencher, a nova categoria é criada e usada no lugar da lista ao lado.</p>
                        @error('incomeNewCategory') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Membro</label>
                        <select wire:model.live="incomeMemberId" class="select mt-1.5 w-full">
                            <option value="">Conjunta / não informado</option>
                            @foreach ($members as $membro)
                                <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($privacyMembers->count() >= 2 && $incomeMemberId !== '')
                        <div class="pt-5">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" wire:model.live="incomeIsPrivate" id="incomeIsPrivate" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                                <label for="incomeIsPrivate" class="text-sm text-slate-600 dark:text-slate-400">Ocultar do meu cônjuge</label>
                            </div>
                            <p class="mt-1 text-xs text-slate-400">Só {{ $members->firstWhere('id', $incomeMemberId)?->name ?? 'o membro escolhido' }} e o consultor verão esta receita e o lançamento criado ao receber.</p>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Conta para creditar (opcional)</label>
                        <select wire:model.live="incomeBankAccountId" class="select mt-1.5 w-full">
                            <option value="">Nenhuma (só lembrete)</option>
                            @foreach ($bankAccounts as $conta)
                                <option value="{{ $conta->id }}">{{ $conta->displayName() }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">Sem conta, “Receber” só marca como recebida: nenhuma receita é criada.</p>
                    </div>

                    <div class="flex items-center gap-2 pt-5">
                        <input type="checkbox" wire:model.live="incomeIsVariable" id="incomeIsVariable" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <label for="incomeIsVariable" class="text-sm text-slate-600 dark:text-slate-400">Valor variável (comissão, freela...)</label>
                    </div>

                    <div class="sm:col-span-2 lg:col-span-3">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Notas (opcional)</label>
                        <textarea wire:model="incomeNotes" rows="2" class="input mt-1.5"></textarea>
                    </div>
                </div>

                <x-form-consequence :lines="$incomeConsequence" />
                <x-form-errors />

                <div class="flex justify-end">
                    <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">{{ $editingIncomeId ? 'Salvar alterações' : 'Salvar receita recorrente' }}</button>
                </div>
            </form>
        </x-modal>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="card p-5">
                <p class="eyebrow">Total do mês</p>
                <p class="figure mt-2 text-2xl font-medium text-slate-900 dark:text-white">{{ Money::format($incomeTotal) }}</p>
            </div>
            <div class="card p-5">
                <p class="eyebrow">Ainda a receber</p>
                <p class="figure mt-2 text-2xl font-medium text-brand-700 dark:text-brand-300">{{ Money::format($incomeOutstanding) }}</p>
            </div>
        </div>

        @if ($incomeOccurrences->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-12 text-center">
                <p class="text-sm text-slate-600 dark:text-slate-300">
                    {{ $hasIncomes ? 'Nenhuma receita neste mês.' : 'Nenhuma receita recorrente cadastrada.' }}
                </p>
                <p class="mt-1 text-xs text-slate-400">
                    Receitas recorrentes são as que se repetem — semanal, mensal ou anual: salário, aluguel recebido.
                </p>
            </div>
        @else
            <ul class="card divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($incomeOccurrences as $ocorrencia)
                    @php $receita = $ocorrencia->recurringIncome; @endphp
                    <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-slate-800 dark:text-slate-200">{{ $receita->name }}</p>
                            <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                previsto {{ $ocorrencia->due_date->format('d/m') }}
                                @if ($receita->category) · {{ $receita->category->name }} @endif
                                @if ($receita->member) · {{ $receita->member->name }} @endif
                                @if ($receita->recurrence !== RecurrenceType::Monthly) · {{ $receita->recurrence->label() }} @endif
                                @if ($receita->is_variable) · valor variável @endif
                            </p>
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-3">
                            <span @class([
                                'rounded-full px-2.5 py-0.5 text-xs font-medium',
                                'bg-brand-100 text-brand-900 dark:bg-brand-500/20 dark:text-brand-100' => $ocorrencia->status === RecurringIncomeStatus::Received,
                                'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => $ocorrencia->status === RecurringIncomeStatus::Pending,
                                'bg-red-100 text-red-900 dark:bg-red-500/15 dark:text-red-300' => $ocorrencia->status === RecurringIncomeStatus::Overdue,
                                'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-300' => $ocorrencia->status === RecurringIncomeStatus::Skipped,
                            ])>{{ $ocorrencia->status->label() }}</span>

                            @if ($ocorrencia->status->isOutstanding())
                                @if ($receita->is_variable)
                                    <div>
                                        <input
                                            wire:model="valorPago.{{ $ocorrencia->id }}"
                                            type="text"
                                            placeholder="{{ Money::format($receita->amount, false) }}"
                                            class="w-28 input py-1.5 tabular-nums"
                                        >
                                        @error('valorPago.'.$ocorrencia->id)
                                            <p class="mt-0.5 text-xs text-red-700 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @else
                                    <span class="text-sm tabular-nums text-slate-800 dark:text-slate-200">{{ Money::format($receita->amount) }}</span>
                                @endif

                                <button wire:click="receive('{{ $ocorrencia->id }}')" class="btn-primary px-3 py-1.5">
                                    Receber
                                </button>
                                <x-acao tipo="cancelar" wire:click="skipIncome('{{ $ocorrencia->id }}')">Pular</x-acao>
                            @else
                                <span class="text-sm tabular-nums text-slate-800 dark:text-slate-200">{{ Money::format($ocorrencia->effectiveAmount()) }}</span>
                                @if ($ocorrencia->received_at)
                                    <span class="text-xs text-slate-400">em {{ $ocorrencia->received_at->format('d/m') }}</span>
                                @endif
                            @endif

                            @if ($confirmingDeleteIncomeId === $receita->id)
                                <span class="text-xs text-slate-500 dark:text-slate-400">Confirma?</span>
                                <x-acao tipo="remover" icone="certo" wire:click="deleteIncome('{{ $receita->id }}')">Sim</x-acao>
                                <x-acao icone="x" wire:click="cancelDeleteIncome">Não</x-acao>
                            @else
                                <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                                    <button type="button" @click="open = !open" class="btn-ghost px-2 py-1.5" aria-label="Mais ações">
                                        <x-nav-icon name="dots" class="h-4 w-4" />
                                    </button>
                                    <div x-show="open" x-transition x-cloak @click="open = false" class="absolute right-0 z-10 mt-1 w-32 overflow-hidden rounded-xl bg-white py-1 shadow-card ring-1 ring-brand-950/5 dark:bg-slate-800 dark:ring-white/10">
                                        <button wire:click="editIncome('{{ $receita->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700">Editar</button>
                                        <button wire:click="confirmDeleteIncome('{{ $receita->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">Excluir</button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif

</div>
