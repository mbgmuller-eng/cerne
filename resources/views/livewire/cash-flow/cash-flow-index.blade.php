@use('App\Support\Money')
@use('App\Enums\Necessity')
@use('App\Enums\InvoiceStatus')

<div class="space-y-6">

    {{-- Tira o ?acao= do endereço depois de usado: recarregar a página não deve reabrir o formulário. --}}
    <div
        x-data
        x-init="setTimeout(() => { const u = new URL(window.location.href); if (u.searchParams.has('acao')) { u.searchParams.delete('acao'); history.replaceState(history.state, '', u); } }, 300)"
        class="hidden"
    ></div>

    {{-- Cabeçalho e navegação de mês ---------------------------------- --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Fluxo de caixa</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Receitas e despesas do mês, com os filtros que você escolher.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('cashflow.analytics', array_filter(['ano' => $year, 'mes' => $month])) }}" class="btn-ghost px-3 py-1.5" data-ir-analises>Análises</a>
            <button wire:click="toggleIncomeForm" class="btn-secondary px-3 py-1.5">+ Receita</button>
            <button wire:click="toggleExpenseForm" class="btn-primary px-3 py-1.5">+ Despesa</button>

            {{-- @quick-voice: o item "Falar despesa" do botão "+" fixo (x-quick-add). --}}
            <div x-data="voiceExpense()" @quick-voice.window="suportado && ! gravando && alternar()" class="contents">
                <button
                    type="button"
                    x-show="suportado"
                    x-cloak
                    @click="alternar()"
                    :disabled="processando"
                    :class="[gravando ? 'btn-primary' : 'btn-secondary', @js($realcarVoz) && ! gravando && ! processando ? 'ring-4 ring-accent-400/50 animate-pulse' : '']"
                    class="px-3 py-1.5 disabled:opacity-60"
                    x-text="rotulo()"
                ></button>
                <p x-show="erro" x-text="erro" x-cloak class="w-full text-xs text-red-700 dark:text-red-400"></p>
                @if ($realcarVoz)
                    <p x-show="suportado && ! gravando && ! processando" x-cloak class="w-full text-xs text-slate-500 dark:text-slate-400">Toque em "Falar despesa" e diga o gasto.</p>
                @endif
            </div>
        </div>
    </div>

    {{-- O mês fica numa faixa própria, grudada abaixo do cabeçalho no celular enquanto a página rola (ver x-seletor-mes). --}}
    <x-seletor-mes :rotulo="$periodLabel" class="w-full lg:w-auto" />

    {{-- Casal / cada membro — só quando há algo marcado como oculto ---- --}}
    @if ($showPrivacyTabs)
        <x-privacy-tabs :members="$privacyMembers" :view-as="$viewAs" />
    @endif

    {{-- Aplicar categoria a lançamentos com mesma descrição e valor ---- --}}
    @if ($duplicatas)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
            <p>
                {{ $duplicatas['quantidade'] }} {{ $duplicatas['quantidade'] === 1 ? 'lançamento tem' : 'lançamentos têm' }}
                a mesma descrição e valor — aplicar essa categoria a eles também?
            </p>
            <div class="flex shrink-0 gap-2 flex-wrap">
                <x-acao icone="x" wire:click="descartarDuplicatas">Não, só este</x-acao>
                <button wire:click="aplicarCategoriaAosDuplicados" class="btn-primary px-3 py-1.5">Aplicar a todos</button>
            </div>
        </div>
    @endif

    {{-- Nova despesa ----------------------------------------------------- --}}
    <x-modal wire-model="showExpenseForm">
        <form wire:submit="saveExpense" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingExpenseId ? 'Editar despesa' : 'Nova despesa' }}</h2>
                <button type="button" wire:click="toggleExpenseForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <div class="grid gap-4 @sm:grid-cols-2 @lg:grid-cols-3">
                <div class="@lg:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Descrição</label>
                    <input type="text" wire:model="expenseDescription" class="input mt-1.5" placeholder="Ex.: Supermercado">
                    @error('expenseDescription') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor</label>
                    <input type="number" step="0.01" min="0.01" wire:model.live.blur="expenseAmount" class="input mt-1.5" placeholder="0,00">
                    @error('expenseAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data</label>
                    <input type="date" wire:model.live="expenseDate" class="input mt-1.5">
                    @error('expenseDate') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="@sm:col-span-2 @lg:col-span-3 flex items-center gap-2 rounded-lg bg-emerald-50 px-3 py-2 dark:bg-emerald-500/10">
                    <input type="checkbox" wire:model.live="expenseIsRefund" id="expenseIsRefund" class="h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                    <div>
                        <label for="expenseIsRefund" class="text-sm font-medium text-emerald-900 dark:text-emerald-200">Estorno ou cashback</label>
                        <p class="text-xs text-emerald-900/70 dark:text-emerald-200/70">Dinheiro de volta: abate a fatura ou o mês e dispensa categoria.</p>
                    </div>
                </div>

                @unless ($expenseIsRefund)
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Necessidade</label>
                        <select wire:model.live="expenseNecessity" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach (Necessity::options() as $valor => $rotulo)
                                <option value="{{ $valor }}">{{ $rotulo }}</option>
                            @endforeach
                        </select>
                        @error('expenseNecessity') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-slate-400">Define as categorias da lista. Investimento mostra só categorias de investimento.</p>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
                        <select wire:model.live="expenseCategoryId" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach ($expenseFormCategories as $categoria)
                                <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                            @endforeach
                        </select>
                        @error('expenseCategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    @unless ($expenseNecessity === Necessity::Investment->value)
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Subcategoria</label>
                            <select wire:model="expenseSubcategoryId" class="select mt-1.5 w-full" @if ($expenseCategoryId === '') disabled @endif>
                                <option value="">Selecione</option>
                                @foreach ($expenseSubcategories as $sub)
                                    <option value="{{ $sub->id }}">{{ $sub->name }}</option>
                                @endforeach
                            </select>
                            @error('expenseSubcategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Ou crie uma subcategoria</label>
                            <input type="text" wire:model="expenseNewSubcategory" class="input mt-1.5" placeholder="Ex.: Terapia">
                            <p class="mt-1 text-xs text-slate-400">Se preencher, a nova subcategoria é criada e usada no lugar da lista ao lado.</p>
                        </div>
                    @endunless
                @endunless

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Membro</label>
                    <select wire:model.live="expenseMemberId" class="select mt-1.5 w-full">
                        <option value="">Conjunta / não informado</option>
                        @foreach ($members as $membro)
                            <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-400">Sem membro, a despesa é da família. Em compra no cartão, vale o dono do cartão.</p>
                </div>

                @if ($privacyMembers->count() >= 2 && $expenseMemberId !== '')
                    <div class="pt-5">
                        <div class="flex items-center gap-2">
                            <input type="checkbox" wire:model.live="expenseIsPrivate" id="expenseIsPrivate" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                            <label for="expenseIsPrivate" class="text-sm text-slate-600 dark:text-slate-400">Ocultar do meu cônjuge</label>
                        </div>
                        <p class="mt-1 text-xs text-slate-400">Só {{ $members->firstWhere('id', $expenseMemberId)?->name ?? 'o membro escolhido' }} e o consultor verão este lançamento.</p>
                    </div>
                @endif

                @if ($editingExpenseId)
                    {{-- Editar não troca cartão/conta de lugar — é mudança
                         estrutural (fatura, parcelamento), não cabe aqui. --}}
                    @if ($expensePaymentMethod === 'cartao')
                        <div class="@sm:col-span-2 @lg:col-span-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500 dark:bg-slate-700 dark:text-slate-400">
                            Despesa de cartão: o cartão e o parcelamento não podem ser alterados por aqui.
                        </div>
                    @else
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Conta (opcional)</label>
                            <select wire:model.live="expenseBankAccountId" class="select mt-1.5 w-full">
                                <option value="">Sem débito em conta</option>
                                @foreach ($bankAccounts as $conta)
                                    <option value="{{ $conta->id }}">{{ $conta->displayName() }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                @else
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Pagamento</label>
                        <select wire:model.live="expensePaymentMethod" class="select mt-1.5 w-full">
                            <option value="outro">Conta / dinheiro</option>
                            <option value="cartao">Cartão de crédito</option>
                        </select>
                    </div>

                    @if ($expensePaymentMethod === 'cartao')
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Cartão</label>
                            <select wire:model.live="expenseCreditCardId" class="select mt-1.5 w-full">
                                <option value="">Selecione</option>
                                @foreach ($creditCards as $cartao)
                                    <option value="{{ $cartao->id }}">{{ $cartao->displayName() }}</option>
                                @endforeach
                            </select>
                            @error('expenseCreditCardId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>

                        @unless ($expenseIsRefund)
                            <div>
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Parcelas</label>
                                <input type="number" min="1" max="{{ $maxInstallments }}" wire:model.live.blur="expenseInstallments" class="input mt-1.5">
                                @error('expenseInstallments') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                                <p class="mt-1 text-xs text-slate-400">1x = à vista. Em 2x ou mais, o valor informado é o total e será dividido igualmente.</p>
                            </div>
                        @endunless
                    @else
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Conta (opcional)</label>
                            <select wire:model.live="expenseBankAccountId" class="select mt-1.5 w-full">
                                <option value="">Sem débito em conta</option>
                                @foreach ($bankAccounts as $conta)
                                    <option value="{{ $conta->id }}">{{ $conta->displayName() }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-slate-400">O saldo da conta é atualizado ao salvar.</p>
                        </div>
                    @endif
                @endif

                <div class="@sm:col-span-2 @lg:col-span-3">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Notas (opcional)</label>
                    <textarea wire:model="expenseNotes" rows="2" class="input mt-1.5"></textarea>
                </div>
            </div>

            <x-form-consequence :lines="$expenseConsequence" />

            <div class="flex justify-end gap-2">
                <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">{{ $editingExpenseId ? 'Salvar alterações' : 'Salvar despesa' }}</button>
            </div>
        </form>
    </x-modal>

    {{-- Nova receita ------------------------------------------------------ --}}
    <x-modal wire-model="showIncomeForm">
        <form wire:submit="saveIncome" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingIncomeId ? 'Editar receita' : 'Nova receita' }}</h2>
                <button type="button" wire:click="toggleIncomeForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <div class="grid gap-4 @sm:grid-cols-2 @lg:grid-cols-3">
                <div class="@lg:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Descrição (opcional)</label>
                    <input type="text" wire:model="incomeDescription" class="input mt-1.5" placeholder="Ex.: Salário de agosto">
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor</label>
                    <input type="number" step="0.01" min="0.01" wire:model.live.blur="incomeAmount" class="input mt-1.5" placeholder="0,00">
                    @error('incomeAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data de recebimento</label>
                    <input type="date" wire:model.live="incomeDate" class="input mt-1.5">
                    @error('incomeDate') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
                    <select wire:model="incomeCategoryId" class="select mt-1.5 w-full">
                        <option value="">Selecione</option>
                        @foreach ($incomeCategories as $categoria)
                            <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                        @endforeach
                    </select>
                    @error('incomeCategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Ou crie uma categoria</label>
                    <input type="text" wire:model="incomeNewCategory" class="input mt-1.5" maxlength="100" placeholder="Ex.: Aluguel recebido" data-nova-categoria-receita>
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
                        <p class="mt-1 text-xs text-slate-400">Só {{ $members->firstWhere('id', $incomeMemberId)?->name ?? 'o membro escolhido' }} e o consultor verão este lançamento.</p>
                    </div>
                @endif

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Conta (opcional)</label>
                    <select wire:model.live="incomeBankAccountId" class="select mt-1.5 w-full">
                        <option value="">Sem crédito em conta</option>
                        @foreach ($bankAccounts as $conta)
                            <option value="{{ $conta->id }}">{{ $conta->displayName() }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-400">O saldo da conta é atualizado ao salvar.</p>
                </div>

                <div class="pt-5">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="incomeRecurring" id="incomeRecurring" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <label for="incomeRecurring" class="text-sm text-slate-600 dark:text-slate-400">Recorrente</label>
                    </div>
                    <p class="mt-1 text-xs text-slate-400">Só coloca a etiqueta “recorrente” neste lançamento. Para repetir todo mês, use Contas fixas.</p>
                </div>

                <div class="@sm:col-span-2 @lg:col-span-3">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Notas (opcional)</label>
                    <textarea wire:model="incomeNotes" rows="2" class="input mt-1.5"></textarea>
                </div>
            </div>

            <x-form-consequence :lines="$incomeConsequence" />

            <div class="flex justify-end gap-2">
                <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">{{ $editingIncomeId ? 'Salvar alterações' : 'Salvar receita' }}</button>
            </div>
        </form>
    </x-modal>

    {{-- Editar despesas selecionadas em massa ---------------------------- --}}
    <x-modal wire-model="showBulkEditForm">
        <form wire:submit="aplicarEdicaoEmMassa" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Editar {{ count($selecionadas) }} despesas selecionadas</h2>
                <button type="button" wire:click="toggleBulkEditForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <p class="text-xs text-slate-400">
                Necessidade, categoria e subcategoria abaixo serão aplicadas a todas as selecionadas — os demais dados (descrição, valor, data...) continuam como estão.
            </p>

            <div class="grid gap-4 @sm:grid-cols-2 @lg:grid-cols-3">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Necessidade</label>
                    <select wire:model.live="bulkNecessity" class="select mt-1.5 w-full">
                        <option value="">Selecione</option>
                        @foreach (Necessity::options() as $valor => $rotulo)
                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                        @endforeach
                    </select>
                    @error('bulkNecessity') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
                    <select wire:model.live="bulkCategoryId" class="select mt-1.5 w-full">
                        <option value="">Selecione</option>
                        @foreach ($bulkFormCategories as $categoria)
                            <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                        @endforeach
                    </select>
                    @error('bulkCategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                @unless ($bulkNecessity === Necessity::Investment->value)
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Subcategoria</label>
                        <select wire:model="bulkSubcategoryId" class="select mt-1.5 w-full" @if ($bulkCategoryId === '') disabled @endif>
                            <option value="">Selecione</option>
                            @foreach ($bulkSubcategories as $sub)
                                <option value="{{ $sub->id }}">{{ $sub->name }}</option>
                            @endforeach
                        </select>
                        @error('bulkSubcategoryId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Ou crie uma subcategoria</label>
                        <input type="text" wire:model="bulkNewSubcategory" class="input mt-1.5" placeholder="Ex.: Previdência Privada" @if ($bulkCategoryId === '') disabled @endif>
                    </div>
                @endunless
            </div>

            <div class="flex justify-end">
                <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">Aplicar a {{ count($selecionadas) }} despesas</button>
            </div>
        </form>
    </x-modal>

    {{-- Regra de orçamento do mês que se está olhando --}}
    <livewire:budget.rule-summary :year="$year" :month="$month" :key="'regra-'.$year.'-'.$month" />

    {{-- Totais -------------------------------------------------------- --}}
    <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-5">
            <p class="eyebrow">Receitas</p>
            <p class="figure mt-2 text-2xl font-medium text-brand-800 dark:text-brand-300">{{ Money::format($totalIncome) }}</p>
        </div>

        <div class="card p-5">
            <p class="eyebrow">Despesas</p>
            <p class="figure mt-2 text-2xl font-medium text-amber-700 dark:text-amber-400">{{ Money::format($totalExpense) }}</p>
        </div>

        <div class="card p-5">
            <p class="eyebrow">Sobra do mês</p>
            <p class="figure mt-2 text-2xl font-medium {{ (float) $balance < 0 ? 'text-red-700 dark:text-red-400' : 'text-slate-900 dark:text-white' }}">
                {{ Money::format($balance) }}
            </p>
        </div>
    </div>

    {{-- Composição por necessidade ------------------------------------ --}}
    @if ((float) $totalExpense > 0)
        <div class="card p-5">
            <p class="eyebrow">Composição das despesas</p>

            <div class="mt-3 flex h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-700">
                @foreach (Necessity::cases() as $caso)
                    @php $pct = Money::percentageOf($byNecessity[$caso->value], $totalExpense); @endphp
                    @if ($pct > 0)
                        <div style="width: {{ $pct }}%; background: {{ $caso->color() }}" title="{{ $caso->label() }}"></div>
                    @endif
                @endforeach
            </div>

            <div class="mt-3 flex flex-wrap gap-4">
                @foreach (Necessity::cases() as $caso)
                    <div class="flex items-center gap-2">
                        <span class="h-2.5 w-2.5 rounded-full" style="background: {{ $caso->color() }}"></span>
                        <span class="text-xs text-slate-600 dark:text-slate-400">
                            {{ $caso->label() }} · {{ Money::format($byNecessity[$caso->value]) }}
                            <span class="text-slate-400">
                                ({{ Money::percentageOf($byNecessity[$caso->value], $totalExpense) }}%)
                            </span>
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Filtros -------------------------------------------------------- --}}
    <div class="flex flex-wrap items-end gap-3 card p-4">
        <div>
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Necessidade</label>
            <select wire:model.live="necessity" class="select mt-1.5">
                <option value="">Todas</option>
                @foreach (Necessity::options() as $valor => $rotulo)
                    <option value="{{ $valor }}">{{ $rotulo }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
            <select wire:model.live="categoryId" class="select mt-1.5">
                <option value="">Todas</option>
                @foreach ($categories as $categoria)
                    <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Subcategoria</label>
            <select wire:model.live="subcategory" class="select mt-1.5" data-subcategory-filter>
                <option value="">Todas</option>
                @foreach ($filterSubcategories as $nomeSubcategoria)
                    <option value="{{ $nomeSubcategoria }}">{{ $nomeSubcategoria }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Membro</label>
            <select wire:model.live="memberId" class="select mt-1.5">
                {{-- "Consolidado" = todos os membros que este usuário pode ver --}}
                <option value="">Consolidado</option>
                @foreach ($members as $membro)
                    <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                @endforeach
            </select>
        </div>

        @if ($necessity || $categoryId || $subcategory || $memberId)
            <x-acao icone="x" wire:click="clearFilters">Limpar filtros</x-acao>
        @endif
    </div>

    {{-- Despesas ------------------------------------------------------- --}}
    <section>
        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Despesas <span class="font-normal text-slate-400">({{ $expenses->count() }})</span></h2>

        @if (count($selecionadas) > 0)
            <div class="mt-3 flex items-center justify-between gap-3 rounded-xl bg-brand-50 px-4 py-2.5 ring-1 ring-brand-200 dark:bg-brand-500/10 dark:ring-brand-500/20">
                <p class="text-sm text-brand-900 dark:text-brand-100">
                    {{ count($selecionadas) }} {{ count($selecionadas) === 1 ? 'selecionada' : 'selecionadas' }}
                </p>
                <div class="flex items-center gap-3">
                    <button wire:click="limparSelecao" class="text-sm text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200">Cancelar</button>
                    <button wire:click="toggleBulkEditForm" class="btn-primary px-3 py-1.5">Editar selecionadas</button>
                </div>
            </div>
        @endif

        @if ($expenses->isEmpty())
            <div class="mt-3 rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-10 text-center">
                <p class="text-sm text-slate-500 dark:text-slate-400">Nenhuma despesa neste recorte.</p>
            </div>
        @else
            <ul class="mt-3 card divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($expenses as $despesa)
                    @php $faturaPaga = $despesa->isOnCredit() && $despesa->invoice?->status === InvoiceStatus::Paid; @endphp
                    <li class="flex items-center justify-between gap-4 px-5 py-3">
                        <div class="flex min-w-0 items-center gap-3">
                            @unless ($faturaPaga)
                                <input type="checkbox" wire:model.live="selecionadas" value="{{ $despesa->id }}" class="shrink-0 rounded border-slate-300 dark:border-slate-600 text-brand-700 dark:text-brand-400 focus:ring-brand-500">
                            @endunless
                            @if ($despesa->is_refund)
                                <span class="hidden h-8 w-1 shrink-0 rounded-full bg-emerald-500 sm:block"></span>
                            @else
                                <span class="hidden h-8 w-1 shrink-0 rounded-full sm:block" style="background: {{ $despesa->necessity->color() }}"></span>
                            @endif
                            <x-icone-categoria :nome="$despesa->category->name" tamanho="h-9 w-9" />
                            <div class="min-w-0">
                                <p class="truncate text-sm text-slate-800 dark:text-slate-200">{{ $despesa->description }}</p>
                                <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                    {{ $despesa->expense_date->format('d/m') }}
                                    @if ($despesa->is_refund)
                                        · <span class="text-emerald-700 dark:text-emerald-400">Estorno</span>
                                    @else
                                        · {{ $despesa->category->name }}
                                        @if ($despesa->subcategory) › {{ $despesa->subcategory->name }} @endif
                                    @endif
                                    @if ($despesa->member) · {{ $despesa->member->name }} @endif
                                    @if ($despesa->isOnCredit()) · {{ $despesa->creditCard->card_name }} @endif
                                </p>
                            </div>
                        </div>

                        <div class="flex shrink-0 items-center gap-3">
                            <div class="text-right">
                                <p class="text-sm tabular-nums {{ $despesa->is_refund ? 'text-emerald-700 dark:text-emerald-400' : 'text-slate-800 dark:text-slate-200' }}">
                                    {{ $despesa->is_refund ? '-'.Money::format(ltrim($despesa->amount, '-')) : Money::format($despesa->amount) }}
                                </p>
                                @if ($despesa->isInstallment())
                                    <p class="text-xs text-slate-400">parcela {{ $despesa->installmentLabel() }}</p>
                                @endif
                            </div>

                            @if ($faturaPaga)
                                <span class="text-xs text-slate-400" title="Fatura já paga — estorne o pagamento para editar ou excluir">
                                    <x-nav-icon name="lock" class="h-4 w-4" />
                                </span>
                            @elseif ($confirmingDeleteExpenseId === $despesa->id)
                                <span class="text-xs text-slate-500 dark:text-slate-400">Confirma?</span>
                                <x-acao tipo="remover" icone="certo" wire:click="deleteExpense('{{ $despesa->id }}')">Sim</x-acao>
                                <x-acao icone="x" wire:click="cancelDeleteExpense">Não</x-acao>
                            @else
                                <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                                    <button type="button" @click="open = !open" class="btn-ghost px-2 py-1.5" aria-label="Mais ações">
                                        <x-nav-icon name="dots" class="h-4 w-4" />
                                    </button>
                                    <div x-show="open" x-transition x-cloak @click="open = false" class="absolute right-0 z-10 mt-1 w-32 overflow-hidden rounded-xl bg-white py-1 shadow-card ring-1 ring-brand-950/5 dark:bg-slate-800 dark:ring-white/10">
                                        <button wire:click="editExpense('{{ $despesa->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-700">Editar</button>
                                        <button wire:click="confirmDeleteExpense('{{ $despesa->id }}')" type="button" class="block w-full px-3 py-2 text-left text-sm text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">Excluir</button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- Receitas ------------------------------------------------------- --}}
    <section>
        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Receitas <span class="font-normal text-slate-400">({{ $incomes->count() }})</span></h2>

        @if ($incomes->isEmpty())
            <div class="mt-3 rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-10 text-center">
                <p class="text-sm text-slate-500 dark:text-slate-400">Nenhuma receita neste recorte.</p>
            </div>
        @else
            <ul class="mt-3 card divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($incomes as $receita)
                    <li class="flex items-center justify-between gap-4 px-5 py-3">
                        <div class="flex min-w-0 items-center gap-3">
                        <x-icone-categoria :nome="$receita->category->name" tamanho="h-9 w-9" />
                        <div class="min-w-0">
                            <p class="truncate text-sm text-slate-800 dark:text-slate-200">{{ $receita->description ?: $receita->category->name }}</p>
                            <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                {{ $receita->received_date->format('d/m') }}
                                · {{ $receita->category->name }}
                                @if ($receita->member) · {{ $receita->member->name }} @endif
                                @if ($receita->is_recurring) · recorrente @endif
                            </p>
                        </div>
                        </div>

                        <div class="flex shrink-0 items-center gap-3">
                            <p class="text-sm tabular-nums text-brand-800 dark:text-brand-300">{{ Money::format($receita->amount) }}</p>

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
    </section>

</div>
