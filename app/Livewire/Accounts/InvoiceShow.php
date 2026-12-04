<?php

namespace App\Livewire\Accounts;

use App\Enums\InvoiceStatus;
use App\Models\BankAccount;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseRecord;
use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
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
        ]);
    }
}
