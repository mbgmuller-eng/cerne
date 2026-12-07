<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use Illuminate\Database\UniqueConstraintViolationException;
use App\Models\FinancialProfile;
use App\Models\ProfileMember;
use App\Models\Scopes\MemberPrivacyScope;
use App\Models\Scopes\ProfileScope;
use App\Notifications\CreditCardInvoiceDueSoon;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InvoiceService
{
    /**
     * Garante que existe a fatura de uma competência, criando se faltar.
     *
     * Idempotente por construção: o índice único (cartão, ano, mês) impede
     * duplicata mesmo se o job rodar duas vezes — o que acontece quando o
     * cron da hospedagem compartilhada dispara concorrente.
     */
    public function ensureInvoice(CreditCard $card, int $year, int $month): CreditCardInvoice
    {
        $chave = ['credit_card_id' => $card->id, 'year' => $year, 'month' => $month];

        try {
            return CreditCardInvoice::firstOrCreate(
                $chave,
                [
                    'profile_id' => $card->profile_id,
                    'closing_date' => $card->closingDateFor($year, $month),
                    'due_date' => $card->dueDateFor($year, $month),
                    'total_amount' => '0.00',
                    // Fatura criada depois do fechamento (importação, compra com data antiga) já nasce fechada ou vencida.
                    'status' => self::statusFor($card->closingDateFor($year, $month), $card->dueDateFor($year, $month)),
                ],
            );
        } catch (UniqueConstraintViolationException) {
            // Outra execução criou a fatura entre a busca e a gravação (firstOrCreate não é atômico): o índice único segurou, devolve a que já existe.
            // Sem o escopo de perfil: a rotina do cron não tem perfil ativo e a fatura é do cartão que acabamos de receber.
            return CreditCardInvoice::withoutProfileScope()->where($chave)->firstOrFail();
        }
    }

    /**
     * A situação de uma fatura ainda não paga pelas datas dela, na mesma regra da rotina diária (runDailyMaintenance): aberta
     * até o dia do fechamento, depois fechada, e vencida passado o vencimento.
     */
    public static function statusFor(CarbonImmutable $closing, CarbonImmutable $due, ?CarbonImmutable $today = null): InvoiceStatus
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();

        if ($closing->startOfDay()->greaterThanOrEqualTo($today)) {
            return InvoiceStatus::Open;
        }

        return $due->startOfDay()->lessThan($today) ? InvoiceStatus::Overdue : InvoiceStatus::Closed;
    }

    /** A fatura em que uma compra desta data cai. */
    public function invoiceForPurchase(CreditCard $card, CarbonImmutable $purchaseDate): CreditCardInvoice
    {
        [$year, $month] = $card->billingPeriodFor($purchaseDate);

        return $this->ensureInvoice($card, $year, $month);
    }

    /**
     * Recalcula o total a partir dos lançamentos vinculados.
     *
     * A soma vem do banco, não de um contador incremental: um contador
     * dessincroniza silenciosamente na primeira exclusão de lançamento que
     * escapar do fluxo normal, e ninguém percebe até a fatura não bater.
     */
    public function recalculateTotal(CreditCardInvoice $invoice): CreditCardInvoice
    {
        $total = DB::table('expense_records')
            ->where('credit_card_invoice_id', $invoice->id)
            ->sum('amount');

        $invoice->update(['total_amount' => Money::parse($total ?? 0)]);

        return $invoice;
    }

    /**
     * Fecha a fatura cuja data de fechamento já passou. Compras a partir
     * daqui vão para o ciclo seguinte.
     */
    public function close(CreditCardInvoice $invoice): CreditCardInvoice
    {
        if ($invoice->status === InvoiceStatus::Open) {
            $invoice->update(['status' => InvoiceStatus::Closed]);
        }

        return $invoice;
    }

    /**
     * Paga a fatura e debita a conta escolhida.
     *
     * Em transação: uma fatura marcada como paga sem o débito da conta
     * inflaria o patrimônio do cliente — exatamente o tipo de erro que
     * ninguém confere manualmente.
     */
    public function pay(
        CreditCardInvoice $invoice,
        BankAccount $account,
        ?string $amount = null,
        ?CarbonImmutable $paidAt = null,
    ): CreditCardInvoice {
        $amount = Money::parse($amount ?? $invoice->total_amount);
        $paidAt ??= CarbonImmutable::now();

        return DB::transaction(function () use ($invoice, $account, $amount, $paidAt): CreditCardInvoice {
            $invoice->update([
                'status' => InvoiceStatus::Paid,
                'paid_at' => $paidAt,
                'paid_amount' => $amount,
                'paid_from_account_id' => $account->id,
            ]);

            $account->applyToBalance('-'.$amount);

            return $invoice->refresh();
        });
    }

    /**
     * Baixa da fatura a partir de uma linha de extrato: a fatura passa a paga com a data e o valor do extrato e, quando
     * o saldo da conta deve mexer, a conta é debitada, tudo na mesma transação. Idempotente: fatura que já está paga
     * não é paga de novo (o travamento de linha evita a corrida entre duas revisões abertas ao mesmo tempo).
     *
     * `$moverSaldo` falso é o relatório antigo de outro aplicativo, cujo saldo já reflete o pagamento: a fatura é
     * marcada como paga sem conta de origem, então estornar o pagamento depois também não devolve saldo que nunca saiu.
     *
     * @return bool verdadeiro se a baixa foi feita agora; falso se a fatura já estava paga
     */
    public function payFromStatement(CreditCardInvoice $invoice, ?BankAccount $account, string $amount, CarbonImmutable $paidAt, bool $moverSaldo = true): bool
    {
        return DB::transaction(function () use ($invoice, $account, $amount, $paidAt, $moverSaldo): bool {
            $fatura = CreditCardInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($fatura->status === InvoiceStatus::Paid) {
                return false;
            }

            $debitar = $moverSaldo && $account !== null;
            $valor = ltrim(Money::parse($amount), '-');

            $fatura->update([
                'status' => InvoiceStatus::Paid,
                'paid_at' => $paidAt->toDateString(),
                'paid_amount' => $valor,
                'paid_from_account_id' => $debitar ? $account->id : null,
            ]);

            if ($debitar) {
                $account->applyToBalance('-'.$valor);
            }

            return true;
        });
    }

    /**
     * Estorna o pagamento: devolve o saldo debitado e volta a fatura pra
     * "fechada" — o estado anterior ao pagamento na sequência normal
     * (Open → Closed → Paid). Único jeito de corrigir uma despesa de
     * cartão depois que a fatura já foi paga: estorna, edita, paga de novo.
     */
    public function unpay(CreditCardInvoice $invoice): CreditCardInvoice
    {
        if ($invoice->status !== InvoiceStatus::Paid) {
            throw new \RuntimeException('Esta fatura não está paga.');
        }

        return DB::transaction(function () use ($invoice): CreditCardInvoice {
            $invoice->paidFromAccount?->applyToBalance($invoice->paid_amount);

            $invoice->update([
                'status' => InvoiceStatus::Closed,
                'paid_at' => null,
                'paid_amount' => null,
                'paid_from_account_id' => null,
            ]);

            return $invoice->refresh();
        });
    }

    /**
     * Rotina diária: fecha o que venceu o fechamento e marca como vencida
     * a fatura não paga que passou do vencimento.
     *
     * @return array{closed: int, overdue: int}
     */
    public function runDailyMaintenance(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now();

        $closed = CreditCardInvoice::withoutProfileScope()
            ->where('status', InvoiceStatus::Open)
            ->whereDate('closing_date', '<', $today)
            ->update(['status' => InvoiceStatus::Closed]);

        $overdue = CreditCardInvoice::withoutProfileScope()
            ->where('status', InvoiceStatus::Closed)
            ->whereDate('due_date', '<', $today)
            ->update(['status' => InvoiceStatus::Overdue]);

        return ['closed' => $closed, 'overdue' => $overdue];
    }

    /**
     * Notifica quem vai ter uma fatura vencendo daqui a
     * `cerne.notifications.days_before_due` dias.
     *
     * @return int quantas notificações foram enviadas
     */
    public function notifyUpcomingDueDates(?CarbonImmutable $hoje = null, ?int $diasAntes = null): int
    {
        $hoje ??= CarbonImmutable::now();
        $alvo = $hoje->addDays($diasAntes ?? config('cerne.notifications.days_before_due'))->toDateString();
        $notificados = 0;

        CreditCardInvoice::withoutProfileScope()
            ->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::Closed])
            ->whereDate('due_date', $alvo)
            ->with(['creditCard' => fn ($q) => $q
                ->withoutGlobalScope(ProfileScope::class)
                ->withoutGlobalScope(MemberPrivacyScope::class)])
            ->chunkById(200, function ($faturas) use (&$notificados): void {
                foreach ($faturas as $fatura) {
                    if ($fatura->creditCard === null) {
                        continue;
                    }

                    foreach ($this->recipientsFor($fatura->creditCard) as $user) {
                        if ($this->alreadyNotifiedToday($user, CreditCardInvoiceDueSoon::class, 'credit_card_invoice_id', $fatura->id)) {
                            continue;
                        }

                        $user->notify(CreditCardInvoiceDueSoon::forInvoice($fatura));
                        $notificados++;
                    }

                    $notificados += app(FamilyNotifier::class)->invoiceDueSoon($fatura);
                }
            });

        return $notificados;
    }

    /**
     * Réplica manual da lógica de MemberPrivacyScope pra CreditCard — sem
     * ProfileContext ativo aqui (é o cron).
     *
     * @return Collection<int, \App\Models\User>
     */
    private function recipientsFor(CreditCard $card): Collection
    {
        if ($card->member_id === null || $card->visible_to_partner || $card->is_joint) {
            return FinancialProfile::find($card->profile_id)
                ?->activeMembers()->whereNotNull('user_id')->with('user')->get()
                ->pluck('user')->filter()->values() ?? collect();
        }

        return collect([ProfileMember::find($card->member_id)?->user])->filter();
    }

    /** Evita duplicar aviso se a rotina for reexecutada manualmente no mesmo dia. */
    private function alreadyNotifiedToday(\App\Models\User $user, string $tipo, string $chave, string $id): bool
    {
        return $user->notifications()
            ->where('type', $tipo)
            ->whereJsonContains("data->{$chave}", $id)
            ->whereDate('created_at', today())
            ->exists();
    }
}
