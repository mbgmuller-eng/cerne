@use('App\Support\Money')

<div class="space-y-6">

    <div>
        <a href="{{ route('accounts.index') }}" class="text-sm text-slate-500 dark:text-slate-400 hover:text-brand-800 dark:hover:text-brand-300">← Contas &amp; Cartões</a>
        <div class="mt-2 flex items-center gap-3">
            {{-- Anterior e próxima: a fatura é sempre um endereço próprio, então o link vale em qualquer lugar. --}}
            @if ($anterior)
                <a href="{{ route('invoices.show', $anterior) }}" wire:navigate data-fatura-anterior class="btn-secondary px-2.5 py-1.5" aria-label="Fatura anterior, de {{ $anterior->competenceLabel() }}" title="Fatura de {{ $anterior->competenceLabel() }}">‹</a>
            @else
                <span class="btn-secondary px-2.5 py-1.5 opacity-40" aria-hidden="true">‹</span>
            @endif
            <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">
                Fatura de {{ $invoice->competenceLabel() }}
            </h1>
            @if ($proxima)
                <a href="{{ route('invoices.show', $proxima) }}" wire:navigate data-fatura-proxima class="btn-secondary px-2.5 py-1.5" aria-label="Próxima fatura, de {{ $proxima->competenceLabel() }}" title="Fatura de {{ $proxima->competenceLabel() }}">›</a>
            @else
                <span class="btn-secondary px-2.5 py-1.5 opacity-40" aria-hidden="true">›</span>
            @endif
        </div>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ $card->displayName() }} · {{ $card->bank_name }} · fecha dia {{ $card->closing_day }} · vence dia {{ $card->due_day }}</p>
    </div>

    @if ($faturas->count() > 1)
        <nav class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1" aria-label="Faturas do cartão" data-faturas-do-cartao
             x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ inline: 'center', block: 'nearest' })">
            @foreach ($faturas as $f)
                @php
                    $ehFutura = \App\Livewire\Accounts\InvoiceShow::isFuture($f, $cicloAtual);
                    $atual = $f->id === $invoice->id;
                    $cor = $f->isPaid() ? 'text-emerald-700 dark:text-emerald-400' : ($ehFutura ? 'text-slate-500 dark:text-slate-400' : 'text-amber-700 dark:text-amber-400');
                @endphp
                <a href="{{ route('invoices.show', $f) }}" wire:navigate @if ($atual) aria-current="page" @endif
                   data-fatura="{{ $f->competenceLabel() }}"
                   class="min-w-[6.5rem] flex-none rounded-xl px-3 py-2 text-left ring-1 {{ $atual ? 'bg-brand-50 ring-2 ring-brand-600 dark:bg-brand-500/10 dark:ring-brand-400' : 'bg-white ring-slate-200 hover:ring-slate-300 dark:bg-slate-800 dark:ring-white/10' }}">
                    <span class="block text-sm font-medium text-slate-800 dark:text-slate-200">{{ $f->competenceLabel() }}</span>
                    <span class="figure block text-xs text-slate-500 dark:text-slate-400">{{ Money::format($f->total_amount) }}</span>
                    <span class="block text-xs {{ $cor }}">{{ $ehFutura ? 'Futura' : $f->status->label() }}</span>
                </a>
            @endforeach
        </nav>
    @endif

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-5">
            <p class="eyebrow">Total</p>
            <p class="figure mt-2 text-2xl font-medium text-slate-900 dark:text-white">{{ Money::format($invoice->total_amount) }}</p>
        </div>

        <div class="card p-5">
            <p class="eyebrow">Fechamento</p>
            <p class="mt-1 text-lg font-medium text-slate-800 dark:text-slate-200">{{ $invoice->closing_date->format('d/m/Y') }}</p>
        </div>

        <div class="card p-5">
            <p class="eyebrow">Vencimento</p>
            <p class="mt-1 text-lg font-medium text-slate-800 dark:text-slate-200">{{ $invoice->due_date->format('d/m/Y') }}</p>
            <p class="mt-1 text-xs {{ $invoice->isPaid() ? 'text-brand-700 dark:text-brand-300' : 'text-amber-700 dark:text-amber-400' }}" data-fatura-situacao>
                {{ $futura ? 'Futura' : $invoice->status->label() }}
            </p>
        </div>
    </div>

    @if ($invoice->isPaid())
        <div class="rounded-lg border border-brand-200 bg-brand-50 dark:border-brand-500/30 dark:bg-brand-500/10 px-4 py-3 text-sm text-brand-900 dark:text-brand-100">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p>
                    Paga em {{ $invoice->paid_at->format('d/m/Y') }} — {{ Money::format($invoice->paid_amount) }}
                    @if ($invoice->paidFromAccount)
                        · debitado de {{ $invoice->paidFromAccount->bank_name }}
                    @endif
                </p>

                @if ($confirmingUnpay)
                    <span class="text-xs">Confirma o estorno?</span>
                    <x-acao tipo="remover" icone="certo" wire:click="unpay">Sim</x-acao>
                    <x-acao icone="x" wire:click="$set('confirmingUnpay', false)">Não</x-acao>
                @else
                    <x-acao tipo="desfazer" wire:click="$set('confirmingUnpay', true)">Estornar pagamento</x-acao>
                @endif
            </div>
        </div>
    @elseif ($futura)
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600 dark:border-white/10 dark:bg-slate-800/60 dark:text-slate-300" data-fatura-futura>
            Esta fatura ainda não começou a receber compras. O que aparece abaixo são parcelas já lançadas. Ela só pode ser paga depois de fechar, em {{ $invoice->closing_date->format('d/m/Y') }}.
        </div>
    @elseif ($podePagar)
        <form wire:submit="pay" class="card space-y-4 p-5">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Marcar fatura como paga</h2>

            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Conta</label>
                    <select wire:model="payBankAccountId" class="select mt-1.5 w-full">
                        <option value="">Selecione</option>
                        @foreach ($bankAccounts as $conta)
                            <option value="{{ $conta->id }}">{{ $conta->displayName() }}</option>
                        @endforeach
                    </select>
                    @error('payBankAccountId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor pago</label>
                    <input type="number" step="0.01" min="0.01" wire:model="payAmount" class="input mt-1.5">
                    @error('payAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="flex items-end">
                    <button type="submit" class="btn-primary px-4 py-2 w-full" wire:loading.attr="disabled">Marcar como paga</button>
                </div>
            </div>
        </form>
    @endif

    <section>
        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Lançamentos</h2>

        @if ($aviso !== '')
            <p class="mt-2 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:bg-emerald-500/10 dark:text-emerald-300" role="status">{{ $aviso }}</p>
        @endif

        @if (! $podeEditar && $lancamentos->isNotEmpty())
            <p class="mt-1 text-xs text-slate-400">Fatura paga: para editar ou excluir um lançamento, estorne o pagamento antes.</p>
        @endif

        @if ($lancamentos->isEmpty())
            <div class="mt-3 rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-10 text-center">
                <p class="text-sm text-slate-500 dark:text-slate-400">Nenhuma compra nesta fatura.</p>
                <p class="mt-1 text-xs text-slate-400">As compras no cartão e as parcelas distribuídas aparecem aqui.</p>

                @if ($vazia && $podeEditar)
                    <div class="mt-3 flex flex-wrap items-center justify-center gap-2" data-write>
                        @if ($confirmingDeleteInvoice)
                            <span class="text-xs text-slate-600 dark:text-slate-300">Excluir a fatura de {{ $invoice->competenceLabel() }}?</span>
                            <x-acao tipo="remover" icone="certo" wire:click="deleteInvoice">Sim</x-acao>
                            <x-acao icone="x" wire:click="$set('confirmingDeleteInvoice', false)">Não</x-acao>
                        @else
                            <x-acao tipo="remover" wire:click="$set('confirmingDeleteInvoice', true)">Excluir fatura vazia</x-acao>
                        @endif
                    </div>
                @endif
            </div>
        @else
            <ul class="card mt-3 divide-y divide-slate-100 dark:divide-white/10" data-lancamentos-da-fatura>
                @foreach ($lancamentos as $lancamento)
                    <li class="flex flex-col gap-2 px-5 py-3 sm:flex-row sm:items-center sm:justify-between" wire:key="lancamento-{{ $lancamento->id }}">
                        <div class="flex min-w-0 flex-1 items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-slate-800 dark:text-slate-200">{{ $lancamento->description }}</p>
                                <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                    {{ $lancamento->expense_date->format('d/m/Y') }}
                                    @if ($lancamento->category) · {{ $lancamento->category->name }} @endif
                                    @if ($lancamento->isInstallment()) · parcela {{ $lancamento->installmentLabel() }} @endif
                                    @if ($lancamento->is_refund) · estorno @endif
                                </p>
                            </div>
                            <p class="figure shrink-0 text-sm {{ $lancamento->is_refund ? 'text-emerald-700 dark:text-emerald-400' : 'text-slate-800 dark:text-slate-200' }}">{{ Money::format($lancamento->amount) }}</p>
                        </div>

                        @if ($podeEditar)
                            <div class="flex shrink-0 flex-wrap items-center gap-2" data-write>
                                @if ($confirmingDeleteId === $lancamento->id)
                                    <span class="text-xs text-slate-600 dark:text-slate-300">{{ $lancamento->isInstallment() ? 'Excluir só esta parcela?' : 'Excluir?' }}</span>
                                    <x-acao tipo="remover" icone="certo" wire:click="delete('{{ $lancamento->id }}')">Sim</x-acao>
                                    <x-acao icone="x" wire:click="$set('confirmingDeleteId', null)">Não</x-acao>
                                @else
                                    <x-acao wire:click="edit('{{ $lancamento->id }}')">Editar</x-acao>
                                    <x-acao tipo="remover" wire:click="$set('confirmingDeleteId', '{{ $lancamento->id }}')">Excluir</x-acao>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <x-modal wire-model="showEditForm">
        <form wire:submit="save" class="space-y-4" data-editar-lancamento>
            <div class="flex items-baseline justify-between gap-3">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Editar lançamento da fatura</h2>
                <x-acao icone="x" wire:click="$set('showEditForm', false)">Fechar</x-acao>
            </div>

            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Descrição</label>
                <input type="text" wire:model="editDescription" class="input mt-1.5 w-full">
            </div>

            <div class="grid gap-4 @sm:grid-cols-2">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor</label>
                    <input type="number" step="0.01" min="0.01" wire:model.live.blur="editAmount" class="input mt-1.5 w-full">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data</label>
                    <input type="date" wire:model.live.blur="editDate" class="input mt-1.5 w-full">
                </div>
            </div>

            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Fatura</label>
                <select wire:model.live="editInvoice" class="select mt-1.5 w-full">
                    @foreach ($opcoesDeFatura as $valorFatura => $rotuloFatura)
                        <option value="{{ $valorFatura }}">{{ $rotuloFatura }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-400">Mude para levar o lançamento a outra fatura deste cartão. Mudar só a data não troca a fatura.</p>
            </div>

            @if ($editando && ! $editando->is_refund)
                <div class="grid gap-4 @sm:grid-cols-2">
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Necessidade</label>
                        <select wire:model.live="editNecessity" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach (\App\Enums\Necessity::options() as $valor => $rotulo)
                                <option value="{{ $valor }}">{{ $rotulo }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Categoria</label>
                        <select wire:model.live="editCategoryId" class="select mt-1.5 w-full">
                            <option value="">Selecione</option>
                            @foreach ($categorias as $categoria)
                                <option value="{{ $categoria->id }}">{{ $categoria->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($editNecessity !== \App\Enums\Necessity::Investment->value)
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Subcategoria</label>
                            <select wire:model="editSubcategoryId" class="select mt-1.5 w-full" @disabled($editCategoryId === '')>
                                <option value="">Selecione</option>
                                @foreach ($subcategorias as $sub)
                                    <option value="{{ $sub->id }}">{{ $sub->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Ou crie uma subcategoria</label>
                            <input type="text" wire:model="editNewSubcategory" class="input mt-1.5 w-full" placeholder="Ex.: Terapia">
                        </div>
                    @endif
                </div>
            @endif

            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Observações</label>
                <input type="text" wire:model="editNotes" class="input mt-1.5 w-full">
            </div>

            <x-form-consequence :lines="$consequencia" />
            <x-form-errors />

            <div class="flex justify-end">
                <button type="submit" class="btn-primary px-4 py-2" wire:loading.attr="disabled">Salvar alterações</button>
            </div>
        </form>
    </x-modal>

</div>
