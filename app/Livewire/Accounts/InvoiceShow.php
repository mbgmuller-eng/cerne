<?php

namespace App\Livewire\Accounts;

use App\Enums\InvoiceStatus;
use App\Enums\Necessity;
use App\Models\BankAccount;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Services\Extraction\InvoiceInstallmentProjector;
use App\Services\InvoiceService;
use App\Support\Forms\FormConsequence;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Drill-down da tela 4: cartão → fatura → lançamentos.
 *
 * A fatura chega pelo escopo de tenancy (o model usa BelongsToProfile),
 * então uma fatura de outro perfil simplesmente não é encontrada — 404,
 * não 403, para não confirmar que o id existe.
 */
#[Layout('components.layouts.app')]
class InvoiceShow extends Component
{
    public CreditCardInvoice $invoice;

    public string $payBankAccountId = '';

    public string $payAmount = '';

    public bool $confirmingUnpay = false;

    public bool $showEditForm = false;

    public ?string $editingId = null;

    public string $editDescription = '';

    public string $editAmount = '';

    public string $editDate = '';

    public string $editNecessity = '';

    public string $editCategoryId = '';

    public string $editSubcategoryId = '';

    public string $editNewSubcategory = '';

    public string $editNotes = '';

    /** A fatura em que o lançamento fica ("2026-11"). */
    public string $editInvoice = '';

    public ?string $confirmingDeleteId = null;

    public bool $confirmingDeleteInvoice = false;

    /** O retorno de uma ação feita na própria tela (o aviso do layout só aparece em carregamento de página). */
    public string $aviso = '';

    public function mount(CreditCardInvoice $invoice): void
    {
        // Corretor só entra em Seguros — nenhuma tela financeira (mesmo bloqueio das demais).
        abort_if(auth()->user()?->isBroker(), 403);

        $this->invoice = $invoice->load('creditCard', 'paidFromAccount');
        $this->payAmount = $this->invoice->total_amount;
    }

    public function pay(InvoiceService $service): void
    {
        $data = $this->validate([
            'payBankAccountId' => ['required'],
            'payAmount' => ['required', 'numeric', 'gt:0'],
        ], attributes: [
            'payBankAccountId' => 'conta',
            'payAmount' => 'valor',
        ]);

        $conta = BankAccount::query()->findOrFail($data['payBankAccountId']);

        $service->pay($this->invoice, $conta, $data['payAmount']);

        $this->invoice = $this->invoice->fresh(['creditCard', 'paidFromAccount']);
        session()->flash('status', 'Fatura marcada como paga.');
    }

    public function unpay(InvoiceService $service): void
    {
        $service->unpay($this->invoice);

        $this->invoice = $this->invoice->fresh(['creditCard', 'paidFromAccount']);
        $this->payAmount = $this->invoice->total_amount;
        $this->confirmingUnpay = false;
        session()->flash('status', 'Pagamento estornado — a fatura voltou para "fechada".');
    }

    public function edit(string $id): void
    {
        if ($this->travada()) {
            return;
        }

        $despesa = $this->lancamento($id);

        $this->resetValidation();
        $this->aviso = '';
        $this->editingId = $despesa->id;
        $this->editDescription = $despesa->description;
        // O formulário trabalha com valor positivo: o sinal negativo do estorno é interno.
        $this->editAmount = ltrim((string) $despesa->amount, '-');
        $this->editDate = $despesa->expense_date->toDateString();
        $this->editNecessity = $despesa->necessity?->value ?? '';
        $this->editCategoryId = (string) $despesa->category_id;
        $this->editSubcategoryId = (string) $despesa->subcategory_id;
        $this->editNewSubcategory = '';
        $this->editNotes = (string) $despesa->notes;
        $this->editInvoice = $this->competencia($this->invoice);
        $this->confirmingDeleteId = null;
        $this->showEditForm = true;
    }

    public function updatedEditNecessity(): void
    {
        $this->editCategoryId = '';
        $this->editSubcategoryId = '';
    }

    public function updatedEditCategoryId(): void
    {
        $this->editSubcategoryId = '';
    }

    public function save(InvoiceService $service): void
    {
        $despesa = $this->lancamento((string) $this->editingId);

        if ($this->travada()) {
            $this->addError('editAmount', 'Esta fatura já está paga: estorne o pagamento antes de editar.');

            return;
        }

        $estorno = $despesa->is_refund;
        $dados = $this->validate([
            'editDescription' => ['required', 'string', 'max:255'],
            'editAmount' => ['required', 'numeric', 'gt:0'],
            'editDate' => ['required', 'date'],
            'editNecessity' => $estorno ? ['nullable'] : ['required', Rule::enum(Necessity::class)],
            'editCategoryId' => $estorno ? ['nullable'] : ['required'],
            'editNewSubcategory' => ['nullable', 'string', 'max:255'],
            'editNotes' => ['nullable', 'string'],
            'editInvoice' => ['required', Rule::in(array_keys($this->opcoesDeFatura()))],
        ], attributes: [
            'editDescription' => 'descrição',
            'editAmount' => 'valor',
            'editDate' => 'data',
            'editNecessity' => 'necessidade',
            'editCategoryId' => 'categoria',
            'editInvoice' => 'fatura',
        ]);

        $investimento = $this->editNecessity === Necessity::Investment->value;

        if (! $estorno && ! $investimento && $this->editSubcategoryId === '' && trim($this->editNewSubcategory) === '') {
            $this->addError('editSubcategoryId', 'Selecione uma subcategoria (ou crie uma nova).');

            return;
        }

        $move = $dados['editInvoice'] !== $this->competencia($this->invoice);
        [$ano, $mes] = [(int) substr($dados['editInvoice'], 0, 4), (int) substr($dados['editInvoice'], 5, 2)];

        if ($move && CreditCardInvoice::query()->where('credit_card_id', $this->invoice->credit_card_id)->where('year', $ano)->where('month', $mes)->first()?->isPaid()) {
            $this->addError('editInvoice', 'Essa fatura já está paga: estorne o pagamento antes de mover para ela.');

            return;
        }

        // Categoria e subcategoria passam pelo escopo do perfil: id de fora simplesmente não existe aqui.
        $categoria = $estorno ? null : ExpenseCategory::query()->findOrFail($dados['editCategoryId']);
        $subcategoriaId = match (true) {
            $categoria === null || $investimento => null,
            trim($this->editNewSubcategory) !== '' => ExpenseSubcategory::createCustom($categoria, $this->editNewSubcategory)->id,
            default => ExpenseSubcategory::query()->where('category_id', $categoria->id)->findOrFail($this->editSubcategoryId)->id,
        };

        DB::transaction(function () use ($service, $despesa, $dados, $estorno, $categoria, $subcategoriaId, $move, $ano, $mes): void {
            $destino = $move ? $service->ensureInvoice($this->invoice->creditCard, $ano, $mes) : $this->invoice;
            $valor = Money::parse($dados['editAmount']);

            $despesa->update([
                'description' => $dados['editDescription'],
                'amount' => $estorno ? '-'.$valor : $valor,
                'expense_date' => $this->dataDoLancamento($despesa, $dados['editDate'], $dados['editInvoice']),
                'necessity' => $estorno ? null : $dados['editNecessity'],
                'category_id' => $categoria?->id,
                'subcategory_id' => $subcategoriaId,
                'notes' => trim($this->editNotes) !== '' ? trim($this->editNotes) : null,
                'credit_card_invoice_id' => $destino->id,
            ]);

            $service->recalculateTotal($this->invoice);

            if ($move) {
                $service->recalculateTotal($destino);
            }
        });

        $this->recarregar();
        $this->showEditForm = false;
        $this->editingId = null;
        $this->aviso = $move ? 'Lançamento movido para a fatura de '.sprintf('%02d/%d', $mes, $ano).'.' : 'Lançamento atualizado.';
    }

    public function delete(string $id, InvoiceService $service): void
    {
        $despesa = $this->lancamento($id);
        $this->confirmingDeleteId = null;

        if ($this->travada()) {
            return;
        }

        DB::transaction(function () use ($despesa, $service): void {
            $grupo = $despesa->installmentGroup;
            $despesa->delete();
            $service->recalculateTotal($this->invoice);

            // Grupo sem parcela nenhuma não tem por que existir.
            if ($grupo !== null && ! DB::table('expense_records')->where('installment_group_id', $grupo->id)->exists()) {
                $grupo->delete();
            }
        });

        $this->recarregar();
        $this->aviso = 'Lançamento excluído.';
    }

    /** Só fatura sem nenhum lançamento (inclusive o que a pessoa não enxerga) e não paga. */
    public function deleteInvoice(): void
    {
        $this->confirmingDeleteInvoice = false;

        if ($this->travada() || $this->temLancamento()) {
            return;
        }

        $outra = CreditCardInvoice::query()
            ->where('credit_card_id', $this->invoice->credit_card_id)
            ->whereKeyNot($this->invoice->id)
            ->orderByDesc('due_date')
            ->first();

        $this->invoice->delete();

        session()->flash('status', 'Fatura excluída.');
        $this->redirect($outra !== null ? route('invoices.show', $outra) : route('accounts.index'), navigate: true);
    }

    private function lancamento(string $id): ExpenseRecord
    {
        // Sempre dentro da fatura aberta: id de outra fatura, de outro perfil ou oculto de quem pede não é encontrado.
        return ExpenseRecord::query()->where('credit_card_invoice_id', $this->invoice->id)->findOrFail($id);
    }

    private function travada(): bool
    {
        return (bool) CreditCardInvoice::query()->findOrFail($this->invoice->id)->isPaid();
    }

    private function temLancamento(): bool
    {
        return DB::table('expense_records')->where('credit_card_invoice_id', $this->invoice->id)->exists();
    }

    private function recarregar(): void
    {
        $this->invoice = $this->invoice->fresh(['creditCard', 'paidFromAccount']);
        $this->payAmount = $this->invoice->total_amount;
    }

    private function competencia(CreditCardInvoice $invoice): string
    {
        return sprintf('%04d-%02d', $invoice->year, $invoice->month);
    }

    /** @return array<string, string> */
    private function opcoesDeFatura(): array
    {
        return $this->invoice->creditCard->invoiceOptions($this->invoice->year, $this->invoice->month);
    }

    /** Sem mudar de fatura, vale a data digitada; mudando, a data de fora do ciclo novo é ajustada para o mês da fatura. */
    private function dataDoLancamento(ExpenseRecord $despesa, string $digitada, string $fatura): CarbonImmutable
    {
        $data = CarbonImmutable::parse($digitada)->startOfDay();

        if ($fatura === $this->competencia($this->invoice)) {
            return $data;
        }

        $parcela = $despesa->isInstallment() ? [(int) $despesa->installment_number, (int) $despesa->installmentGroup->total_installments] : null;

        return app(InvoiceInstallmentProjector::class)->bookingDate(
            $this->invoice->creditCard,
            [(int) substr($fatura, 0, 4), (int) substr($fatura, 5, 2)],
            $data,
            $parcela,
        );
    }

    /** @return list<string> o quadro "Ao salvar" da edição */
    private function consequencia(): array
    {
        if (! $this->showEditForm || $this->editingId === null || ! is_numeric($this->editAmount) || (float) $this->editAmount <= 0) {
            return [];
        }

        $despesa = ExpenseRecord::query()->with('installmentGroup')->where('credit_card_invoice_id', $this->invoice->id)->find($this->editingId);

        if ($despesa === null || ! array_key_exists($this->editInvoice, $this->opcoesDeFatura()) || InvoiceInstallmentProjector::parseDate($this->editDate) === null) {
            return [];
        }

        $move = $this->editInvoice !== $this->competencia($this->invoice);
        $data = $this->dataDoLancamento($despesa, $this->editDate, $this->editInvoice);
        $valor = Money::parse($this->editAmount);

        return FormConsequence::invoiceExpenseEdit(
            (string) $this->invoice->total_amount,
            (string) $despesa->amount,
            $despesa->is_refund ? '-'.$valor : $valor,
            $move ? $this->invoice->creditCard->dueDateFor((int) substr($this->editInvoice, 0, 4), (int) substr($this->editInvoice, 5, 2)) : null,
            $data->toDateString() === $this->editDate ? null : $data,
            $despesa->isInstallment(),
        );
    }

    /**
     * A fatura ainda não começou a receber compras: é de um ciclo depois do que está aberto hoje. Só existe porque parcelas
     * já lançadas (compra parcelada, projeção da importação) caem nela. Fica só para leitura, não se paga antes de fechar.
     */
    public static function isFuture(CreditCardInvoice $invoice, array $cicloAtual): bool
    {
        return $invoice->status === InvoiceStatus::Open
            && $invoice->year * 12 + $invoice->month > $cicloAtual[0] * 12 + $cicloAtual[1];
    }

    public function render()
    {
        $card = $this->invoice->creditCard;

        // Todas as faturas do cartão, da mais antiga à mais nova (o escopo de perfil e de privacidade vale: só as que a pessoa enxerga).
        $faturas = CreditCardInvoice::query()
            ->where('credit_card_id', $card->id)
            ->orderBy('due_date')
            ->get();
        $posicao = $faturas->search(fn (CreditCardInvoice $f) => $f->id === $this->invoice->id);
        $cicloAtual = $card->billingPeriodFor(CarbonImmutable::today());

        $lancamentos = ExpenseRecord::query()
            ->where('credit_card_invoice_id', $this->invoice->id)
            ->with(['category', 'installmentGroup'])
            ->orderBy('expense_date')
            ->orderBy('created_at')
            ->get();

        return view('livewire.accounts.invoice-show', [
            'invoice' => $this->invoice,
            'card' => $card,
            'faturas' => $faturas,
            'anterior' => $posicao !== false && $posicao > 0 ? $faturas[$posicao - 1] : null,
            'proxima' => $posicao !== false ? $faturas->get($posicao + 1) : null,
            'cicloAtual' => $cicloAtual,
            'futura' => self::isFuture($this->invoice, $cicloAtual),
            'lancamentos' => $lancamentos,
            // Aberta ainda está acumulando compra — não faz sentido pagar
            // antes de fechar (ver InvoiceStatus::acceptsNewExpenses()).
            'podePagar' => in_array($this->invoice->status, [InvoiceStatus::Closed, InvoiceStatus::Overdue], true),
            'bankAccounts' => BankAccount::query()->active()->orderBy('bank_name')->get(),
            'podeEditar' => ! $this->invoice->isPaid(),
            'vazia' => $lancamentos->isEmpty() && ! $this->temLancamento(),
            'editando' => $this->showEditForm ? $lancamentos->firstWhere('id', $this->editingId) : null,
            'opcoesDeFatura' => $this->showEditForm ? $this->opcoesDeFatura() : [],
            'categorias' => $this->showEditForm
                ? ExpenseCategory::available()
                    ->when($this->editNecessity === Necessity::Investment->value, fn ($q) => $q->where('necessity', Necessity::Investment->value), fn ($q) => $q->whereNull('necessity'))
                    ->get()
                : collect(),
            'subcategorias' => $this->showEditForm && $this->editCategoryId !== ''
                ? ExpenseSubcategory::query()->where('category_id', $this->editCategoryId)->available()->get()
                : collect(),
            'consequencia' => $this->consequencia(),
        ]);
    }
}
