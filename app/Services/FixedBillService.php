<?php

namespace App\Services;

use App\Enums\DebtInstallmentStatus;
use App\Enums\FixedBillPaymentStatus;
use App\Enums\InvoiceStatus;
use App\Models\DebtInstallment;
use App\Enums\Necessity;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseRecord;
use App\Models\FinancialProfile;
use App\Models\FixedBill;
use App\Models\FixedBillPayment;
use App\Models\ProfileMember;
use App\Models\Scopes\MemberPrivacyScope;
use App\Models\Scopes\ProfileScope;
use App\Notifications\FixedBillDueSoon;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FixedBillService
{
    /** Até quantos meses à frente a tela gera vencimentos ao navegar. */
    public const HORIZON_MONTHS = 12;

    /**
     * Cadastra uma conta fixa nova. A geração dos vencimentos fica pro
     * generateForMonth de sempre — chamado logo em seguida pra quem
     * cadastrou já ver o vencimento do mês corrente na hora.
     *
     * @param  array{
     *     name: string, amount: string, recurrence: \App\Enums\RecurrenceType,
     *     due_day?: ?int, due_weekday?: ?int, due_month?: ?int,
     *     member_id?: ?string, bank_account_id?: ?string, credit_card_id?: ?string,
     *     necessity?: ?Necessity, category_id?: ?string, subcategory_id?: ?string,
     *     is_variable?: bool, notes?: ?string,
     * }  $dados
     */
    public function create(array $dados): FixedBill
    {
        $hoje = CarbonImmutable::now();

        // Sem data de início informada, a conta começa no mês de hoje (nunca antes: ver FixedBill::occurrencesInMonth).
        if (empty($dados['debt_id']) && empty($dados['starts_on'])) {
            $dados['starts_on'] = $hoje->startOfMonth()->toDateString();
        }

        $bill = FixedBill::create($dados);

        $this->generateOccurrencesFor($bill, $hoje->year, $hoje->month);

        // Conta no cartão: o que já venceu neste mês entra na fatura agora, sem esperar a rotina da madrugada.
        $this->postDueCardCharges($hoje, $bill);

        return $bill;
    }

    /** O que `update` fez nos pagamentos já feitos quando a forma de pagamento mudou (a tela conta isso à pessoa). */
    public int $repostedPayments = 0;

    public int $keptPayments = 0;

    /**
     * Edita uma conta fixa existente.
     *
     * Valor, categoria e afins são lidos ao vivo da conta na hora de pay() (ver
     * ali), então a edição já vale para o próximo pagamento. `due_day`/
     * `recurrence` só valem para vencimentos futuros ainda não gerados —
     * mudar o dia não reagenda o vencimento deste mês que já existe.
     *
     * Duas exceções, porque a edição não pode deixar o fluxo de caixa
     * desencontrado do que a tela diz:
     *  - a FORMA DE PAGAMENTO mudou (conta bancária, outra conta, cartão ou nenhuma): os pagamentos já feitos neste mês e nos seguintes
     *    são refeitos (o lançamento antigo sai e o saldo volta; o novo entra na conta nova ou na fatura do cartão);
     *  - a conta passou a COMEÇAR mais tarde: o que estava em aberto antes do novo início sai.
     *
     * @param  array<string, mixed>  $dados
     */
    public function update(FixedBill $bill, array $dados): FixedBill
    {
        $this->repostedPayments = 0;
        $this->keptPayments = 0;

        $antes = ['bank_account_id' => $bill->bank_account_id, 'credit_card_id' => $bill->credit_card_id];

        DB::transaction(function () use ($bill, $dados, $antes): void {
            $bill->update($dados);

            if ($bill->wasChanged('starts_on')) {
                $this->dropOpenBeforeStart($bill);
            }

            if (! $bill->isFromDebt() && ($bill->bank_account_id !== $antes['bank_account_id'] || $bill->credit_card_id !== $antes['credit_card_id'])) {
                $this->repostPaidPayments($bill->refresh(), $antes['credit_card_id']);
            }
        });

        // Conta que passou a ser de cartão: o que já venceu e está em aberto entra na fatura agora.
        $this->postDueCardCharges(null, $bill->refresh());

        return $bill;
    }

    /** Quantos pagamentos já feitos (deste mês em diante) uma troca de forma de pagamento refaria: alimenta o aviso "Ao salvar". */
    public function paidFromThisMonth(FixedBill $bill): int
    {
        if ($bill->isFromDebt()) {
            return 0;
        }

        return FixedBillPayment::withoutProfileScope()
            ->where('fixed_bill_id', $bill->id)
            ->where('status', FixedBillPaymentStatus::Paid)
            ->whereDate('due_date', '>=', CarbonImmutable::now()->startOfMonth()->toDateString())
            ->count();
    }

    /**
     * "Exclui" a conta fixa — nunca um DELETE de verdade: fixed_bill_payments
     * tem cascadeOnDelete, apagar a conta apagaria o histórico de
     * pagamentos junto, inclusive o que já foi pago de verdade. Marca
     * is_active=false (some da geração futura, ver generateForMonth).
     *
     * O histórico fica: o que foi pago e os meses anteriores ao da exclusão continuam como estavam. Do mês da exclusão em diante a conta
     * simplesmente deixa de existir: os vencimentos que ainda estavam em aberto (ou pulados) são APAGADOS, em vez de ficarem a vida
     * inteira como "pulada" nos meses que a conta nunca mais vai ter.
     */
    public function deactivate(FixedBill $bill): void
    {
        DB::transaction(function () use ($bill): void {
            $bill->update(['is_active' => false]);

            FixedBillPayment::withoutProfileScope()
                ->where('fixed_bill_id', $bill->id)
                ->whereIn('status', [FixedBillPaymentStatus::Pending, FixedBillPaymentStatus::Overdue, FixedBillPaymentStatus::Skipped])
                ->whereDate('due_date', '>=', CarbonImmutable::now()->startOfMonth()->toDateString())
                ->get()
                // Um a um (não um DELETE em massa) para o painel e a trilha de auditoria saberem.
                ->each(fn (FixedBillPayment $p) => $p->delete());
        });
    }

    /** Apaga o que está em aberto (ou pulado) antes do mês em que a conta passou a começar. */
    private function dropOpenBeforeStart(FixedBill $bill): void
    {
        if ($bill->starts_on === null) {
            return;
        }

        FixedBillPayment::withoutProfileScope()
            ->where('fixed_bill_id', $bill->id)
            ->whereIn('status', [FixedBillPaymentStatus::Pending, FixedBillPaymentStatus::Overdue, FixedBillPaymentStatus::Skipped])
            ->whereDate('due_date', '<', CarbonImmutable::parse($bill->starts_on)->startOfMonth()->toDateString())
            ->get()
            ->each(fn (FixedBillPayment $p) => $p->delete());
    }

    /**
     * A forma de pagamento da conta mudou: refaz os pagamentos já feitos neste mês e nos seguintes. Para cada um, o lançamento que o "Pagar" criou
     * sai (o saldo da conta antiga volta ou o total da fatura antiga cai) e o pagamento é lançado de novo pela forma NOVA, com o mesmo valor e a mesma data.
     *
     * Ficam como estão (e são contados em `keptPayments`): o pagamento conciliado com um lançamento do extrato (o lançamento não é nosso para apagar) e o que
     * está numa fatura de cartão já paga (mexer descombinaria o que foi debitado).
     */
    private function repostPaidPayments(FixedBill $bill, ?string $cartaoAnteriorId): void
    {
        $pagos = FixedBillPayment::withoutProfileScope()
            ->where('fixed_bill_id', $bill->id)
            ->where('status', FixedBillPaymentStatus::Paid)
            ->whereDate('due_date', '>=', CarbonImmutable::now()->startOfMonth()->toDateString())
            ->orderBy('due_date')
            ->get();

        foreach ($pagos as $pagamento) {
            // Conciliado: a despesa é um lançamento que já existia (extrato). A forma de pagamento da conta não a desfaz.
            if ($pagamento->expense_id !== null && ! $pagamento->expense_generated) {
                $this->keptPayments++;

                continue;
            }

            try {
                $this->releaseExpense($pagamento, $bill, $cartaoAnteriorId);
            } catch (\InvalidArgumentException) {
                $this->keptPayments++;

                continue;
            }

            $pagamento->update(['expense_id' => null, 'expense_generated' => false]);
            $this->settleExpense($pagamento, $bill, Money::parse($pagamento->amount_paid), CarbonImmutable::parse($pagamento->paid_at ?? $pagamento->due_date), null);
            $this->repostedPayments++;
        }
    }

    /**
     * Gera os vencimentos do mês para todas as contas ativas.
     *
     * Roda sem escopo de perfil de propósito: é uma rotina do sistema que
     * atravessa todos os clientes.
     *
     * @return int quantos vencimentos foram criados
     */
    public function generateForMonth(int $year, int $month): int
    {
        // Mês além do horizonte não gera nada: navegar para a frente na tela não pode encher a tabela de vencimentos de anos que ninguém pediu.
        $hoje = CarbonImmutable::now();

        if ($year * 12 + $month > $hoje->year * 12 + $hoje->month + self::HORIZON_MONTHS) {
            return 0;
        }

        $criados = 0;

        FixedBill::withoutProfileScope()
            ->where('is_active', true)
            ->chunkById(200, function ($contas) use ($year, $month, &$criados): void {
                foreach ($contas as $conta) {
                    $criados += $this->generateOccurrencesFor($conta, $year, $month);
                }
            });

        return $criados;
    }

    /**
     * Gera os vencimentos de UMA conta numa competência.
     *
     * Idempotente por (conta, due_date) — não por (conta, ano, mês): conta
     * semanal tem 4-5 vencimentos no mesmo mês, cada um com sua própria
     * data. O cron da hospedagem compartilhada pode disparar duas vezes; é
     * o índice único de fixed_bill_payments que garante que isso não
     * duplica nada, esta checagem aqui é só pra não gerar a query de INSERT
     * à toa.
     */
    private function generateOccurrencesFor(FixedBill $conta, int $year, int $month): int
    {
        // Conta que nasceu de uma dívida: um vencimento por parcela em aberto do mês (a data e o valor são os da parcela, não os de uma recorrência).
        if ($conta->isFromDebt()) {
            return app(DebtFixedBillSync::class)->generateMonth($conta, $year, $month);
        }

        $criados = 0;

        foreach ($conta->occurrencesInMonth($year, $month) as $vencimento) {
            $existe = FixedBillPayment::withoutProfileScope()
                ->where('fixed_bill_id', $conta->id)
                ->where('due_date', $vencimento->toDateString())
                ->exists();

            if ($existe) {
                continue;
            }

            try {
                FixedBillPayment::withoutProfileScope()->create([
                    'profile_id' => $conta->profile_id,
                    'fixed_bill_id' => $conta->id,
                    'year' => $vencimento->year,
                    'month' => $vencimento->month,
                    'due_date' => $vencimento,
                    'status' => FixedBillPaymentStatus::Pending,
                ]);
                $criados++;
            } catch (UniqueConstraintViolationException) {
                // Outra execução (o cron, ou a mesma tela aberta em duas abas) criou entre a conferência e a gravação: o índice único segurou, que é o que a idempotência pede.
            }
        }

        return $criados;
    }

    /**
     * Marca como vencido o que passou do vencimento sem pagamento.
     *
     * @return int quantos foram marcados
     */
    public function markOverdue(?CarbonImmutable $hoje = null): int
    {
        $hoje ??= CarbonImmutable::now();

        return FixedBillPayment::withoutProfileScope()
            ->where('status', FixedBillPaymentStatus::Pending)
            ->whereDate('due_date', '<', $hoje->toDateString())
            ->update(['status' => FixedBillPaymentStatus::Overdue]);
    }

    /**
     * Registra o pagamento.
     *
     * Conta de valor variável (luz, água) EXIGE o valor informado: o
     * `amount` da conta é só estimativa, e assumir a estimativa como valor
     * pago corromperia o fluxo de caixa silenciosamente.
     *
     * Quando há conta bancária vinculada, gera também o lançamento de
     * despesa e debita o saldo — senão a conta fixa não apareceria no
     * fluxo de caixa do mês.
     */
    public function pay(
        FixedBillPayment $payment,
        ?string $amount = null,
        ?CarbonImmutable $paidAt = null,
        ?string $userId = null,
    ): FixedBillPayment {
        $bill = $payment->fixedBill;

        // Conta de dívida: quem paga é a parcela (a despesa nasce lá, uma vez só); este vencimento só acompanha.
        if ($bill->isFromDebt()) {
            return $this->payDebtInstallment($payment, $amount, $paidAt, $userId);
        }

        if ($bill->is_variable && $amount === null) {
            throw new \InvalidArgumentException(
                'Conta de valor variável exige informar o valor pago.'
            );
        }

        $valor = Money::parse($amount ?? $bill->amount);
        $paidAt ??= CarbonImmutable::now();

        return DB::transaction(function () use ($payment, $bill, $valor, $paidAt, $userId): FixedBillPayment {
            $payment->update([
                'status' => FixedBillPaymentStatus::Paid,
                'amount_paid' => $valor,
                'paid_at' => $paidAt,
            ]);

            $this->settleExpense($payment, $bill, $valor, CarbonImmutable::parse($paidAt), $userId);

            return $payment->refresh();
        });
    }

    /**
     * O efeito do pagamento no fluxo de caixa, conforme a forma de pagamento da conta AGORA:
     *  - cartão (ativo): a compra entra na fatura (nenhum saldo mexe; o dinheiro sai quando a fatura for paga);
     *  - conta bancária: a despesa nasce e o saldo é debitado;
     *  - nenhuma: o vencimento só fica pago, sem despesa.
     * A despesa criada fica ligada ao vencimento e marcada como gerada por ele (desfazer o pagamento a exclui; a conciliada, que já existia, não).
     */
    private function settleExpense(FixedBillPayment $payment, FixedBill $bill, string $valor, CarbonImmutable $data, ?string $userId): void
    {
        $cartao = $this->activeCard($bill);

        if ($cartao !== null && $bill->category_id !== null) {
            $despesa = $this->launchOnCard($bill, $cartao, $valor, $data->startOfDay(), $userId);
        } elseif ($bill->bank_account_id !== null && $bill->category_id !== null) {
            $despesa = ExpenseRecord::create([
                'profile_id' => $bill->profile_id,
                'member_id' => $bill->member_id,
                'description' => $bill->name,
                'necessity' => $bill->necessity ?? Necessity::Essential,
                'category_id' => $bill->category_id,
                'subcategory_id' => $bill->subcategory_id,
                'amount' => $valor,
                'expense_date' => $data,
                'bank_account_id' => $bill->bank_account_id,
                // A despesa gerada herda a privacidade da conta fixa: sem isto, quem marcou "Ocultar do meu cônjuge" via a despesa aparecer no fluxo dele ao pagar.
                'is_private' => $bill->is_private,
                'created_by_user_id' => $userId ?? $bill->profile->owner_user_id,
            ]);

            BankAccount::withoutProfileScope()
                ->find($bill->bank_account_id)
                ?->applyToBalance('-'.$valor);
        } else {
            return;
        }

        // A ligação impede que essa despesa seja oferecida depois como candidata a "conciliar" outra conta.
        FixedBillPayment::withoutProfileScope()->whereKey($payment->id)->update(['expense_id' => $despesa->id, 'expense_generated' => true]);
    }

    /**
     * Desfaz o pagamento de um vencimento: ele volta a ficar em aberto (ou vencido, se a data já passou).
     *
     *  - a despesa que o "Pagar" criou é EXCLUÍDA (o saldo da conta volta; na fatura do cartão, o total cai). Se ela está numa fatura já paga, recusa:
     *    estorne o pagamento da fatura antes;
     *  - o lançamento conciliado do extrato NÃO é apagado (já existia): só a ligação é solta;
     *  - conta que espelha uma dívida: quem desfaz é a parcela (a despesa dela continua, como em "Desfazer pagamento" na dívida).
     */
    public function unpay(FixedBillPayment $payment): FixedBillPayment
    {
        $bill = $this->billOf($payment);

        if ($payment->status !== FixedBillPaymentStatus::Paid) {
            throw new \InvalidArgumentException('Este vencimento não está pago.');
        }

        if ($bill->isFromDebt()) {
            return $this->unpayDebtInstallment($payment);
        }

        return DB::transaction(function () use ($payment, $bill): FixedBillPayment {
            $this->releaseExpense($payment, $bill, $bill->credit_card_id);

            $payment->update([
                'status' => $this->openStatusFor($payment),
                'amount_paid' => null,
                'paid_at' => null,
                'expense_id' => null,
                'expense_generated' => false,
            ]);

            // Sem refresh(): a rotina de limpeza roda sem perfil ativo, e o escopo de perfil esconderia a linha.
            return $payment;
        });
    }

    /** Volta um vencimento pulado a ficar em aberto. */
    public function reopen(FixedBillPayment $payment): FixedBillPayment
    {
        if ($payment->status !== FixedBillPaymentStatus::Skipped) {
            throw new \InvalidArgumentException('Este vencimento não está pulado.');
        }

        $payment->update(['status' => $this->openStatusFor($payment), 'notes' => null]);

        return $payment;
    }

    /** A conta do vencimento. Sem escopo de perfil: quem chama pode ser uma rotina, que não tem perfil ativo. */
    private function billOf(FixedBillPayment $payment): FixedBill
    {
        if ($payment->relationLoaded('fixedBill') && $payment->fixedBill !== null) {
            return $payment->fixedBill;
        }

        $conta = FixedBill::withoutProfileScope()->findOrFail($payment->fixed_bill_id);
        $payment->setRelation('fixedBill', $conta);

        return $conta;
    }

    private function openStatusFor(FixedBillPayment $payment): FixedBillPaymentStatus
    {
        return CarbonImmutable::parse($payment->due_date)->startOfDay()->lt(CarbonImmutable::today())
            ? FixedBillPaymentStatus::Overdue
            : FixedBillPaymentStatus::Pending;
    }

    /**
     * Tira do fluxo de caixa a despesa que ESTE pagamento gerou: devolve o saldo debitado ou refaz o total da fatura. Não mexe no pagamento em si.
     * Lança InvalidArgumentException se a despesa está numa fatura já paga.
     */
    private function releaseExpense(FixedBillPayment $payment, FixedBill $bill, ?string $cartaoId): void
    {
        $despesa = $this->generatedExpenseOf($payment, $bill, $cartaoId);

        if ($despesa === null) {
            return;
        }

        $fatura = $despesa->credit_card_invoice_id !== null ? CreditCardInvoice::withoutGlobalScopes()->find($despesa->credit_card_invoice_id) : null;

        if ($fatura !== null && $fatura->status === InvoiceStatus::Paid) {
            throw new \InvalidArgumentException('O lançamento deste pagamento está em uma fatura de cartão já paga. Estorne o pagamento da fatura antes de desfazer.');
        }

        if ($despesa->bank_account_id !== null && $despesa->affects_balance) {
            BankAccount::withoutProfileScope()->find($despesa->bank_account_id)?->applyToBalance($despesa->amount);
        }

        $despesa->delete();

        if ($fatura !== null) {
            app(InvoiceService::class)->recalculateTotal($fatura);
        }
    }

    /**
     * A despesa que o próprio "Pagar" (ou o lançamento automático no cartão) criou para este vencimento, ou nula quando não há uma que seja nossa para
     * apagar: pagamento sem despesa (conta sem forma de pagamento) ou conciliado com um lançamento do extrato.
     *
     * Pagamento de cartão feito antes de existir a ligação não guarda a despesa: acha-se a compra pelo que o "Pagar" lança (mesmo cartão, nome, dia e valor), se for uma só.
     */
    private function generatedExpenseOf(FixedBillPayment $payment, FixedBill $bill, ?string $cartaoId): ?ExpenseRecord
    {
        if ($payment->expense_id !== null) {
            return $payment->expense_generated ? ExpenseRecord::withoutGlobalScopes()->find($payment->expense_id) : null;
        }

        return $this->legacyCardExpense($payment, $bill, $cartaoId);
    }

    /**
     * O que desfazer este pagamento vai fazer, para a tela contar antes: 'divida' (a parcela volta a ficar em aberto), 'despesa' (um lançamento nosso será
     * excluído), 'conciliado' (o lançamento do extrato fica, só a ligação sai) ou 'nada' (o vencimento só volta a ficar em aberto).
     *
     * @return array{tipo: string, despesa: ?ExpenseRecord, conta: ?string, cartao: ?string, bloqueado: bool}
     */
    public function undoPreview(FixedBillPayment $payment): array
    {
        $bill = $this->billOf($payment);

        if ($bill->isFromDebt()) {
            return ['tipo' => 'divida', 'despesa' => null, 'conta' => null, 'cartao' => null, 'bloqueado' => false];
        }

        $despesa = $this->generatedExpenseOf($payment, $bill, $bill->credit_card_id);

        if ($despesa === null) {
            return ['tipo' => $payment->expense_id !== null ? 'conciliado' : 'nada', 'despesa' => null, 'conta' => null, 'cartao' => null, 'bloqueado' => false];
        }

        $fatura = $despesa->credit_card_invoice_id !== null ? CreditCardInvoice::withoutGlobalScopes()->find($despesa->credit_card_invoice_id) : null;
        $conta = $despesa->bank_account_id !== null ? BankAccount::withoutProfileScope()->find($despesa->bank_account_id) : null;
        $cartao = $despesa->credit_card_id !== null ? CreditCard::withoutProfileScope()->find($despesa->credit_card_id) : null;

        return [
            'tipo' => 'despesa',
            'despesa' => $despesa,
            'conta' => $conta?->displayName(),
            'cartao' => $cartao?->displayName(),
            'bloqueado' => $fatura !== null && $fatura->status === InvoiceStatus::Paid,
        ];
    }

    private function legacyCardExpense(FixedBillPayment $payment, FixedBill $bill, ?string $cartaoId): ?ExpenseRecord
    {
        if ($cartaoId === null || $payment->amount_paid === null || $payment->paid_at === null) {
            return null;
        }

        $candidatas = ExpenseRecord::withoutGlobalScopes()
            ->where('profile_id', $bill->profile_id)
            ->where('credit_card_id', $cartaoId)
            ->where('description', $bill->name)
            ->whereDate('expense_date', $payment->paid_at->toDateString())
            ->where('amount', $payment->amount_paid)
            ->whereNotIn('id', FixedBillPayment::withoutProfileScope()->whereNotNull('expense_id')->select('expense_id'))
            ->limit(2)
            ->get();

        return $candidatas->count() === 1 ? $candidatas->first() : null;
    }

    /** Desfazer numa conta de dívida: a parcela volta a ficar em aberto (a despesa dela continua) e o vencimento acompanha. */
    private function unpayDebtInstallment(FixedBillPayment $payment): FixedBillPayment
    {
        return DB::transaction(function () use ($payment): FixedBillPayment {
            $parcela = $payment->debt_installment_id !== null
                ? DebtInstallment::query()->lockForUpdate()->find($payment->debt_installment_id)
                : null;

            if ($parcela === null) {
                throw new \InvalidArgumentException('A parcela desta conta fixa não existe mais. Abra a dívida para conferir.');
            }

            if ($parcela->status === DebtInstallmentStatus::Paid) {
                app(DebtService::class)->unlink($parcela);
            } else {
                app(DebtFixedBillSync::class)->reopen($parcela);
            }

            return $payment->refresh();
        });
    }

    /**
     * "Pagar" numa conta fixa que espelha uma dívida: paga a parcela (DebtService::pay: a despesa e o saldo da conta saem lá) e baixa o vencimento
     * com a mesma despesa. Sem isto o mês seria pago duas vezes, uma pela conta fixa e outra pela dívida.
     */
    private function payDebtInstallment(FixedBillPayment $payment, ?string $amount, ?CarbonImmutable $paidAt, ?string $userId): FixedBillPayment
    {
        return DB::transaction(function () use ($payment, $amount, $paidAt, $userId): FixedBillPayment {
            $parcela = $payment->debt_installment_id !== null
                ? DebtInstallment::query()->lockForUpdate()->find($payment->debt_installment_id)
                : null;

            if ($parcela === null) {
                throw new \InvalidArgumentException('A parcela desta conta fixa não existe mais. Abra a dívida para conferir.');
            }

            if ($parcela->status === DebtInstallmentStatus::Open) {
                app(DebtService::class)->pay($parcela, $paidAt ?? CarbonImmutable::now(), $amount, null, $userId);
                $parcela = $parcela->refresh();
            }

            return app(DebtFixedBillSync::class)->settle($payment->refresh(), $parcela);
        });
    }

    /** Pula o mês — conta que não veio, serviço cancelado no meio do ciclo. */
    public function skip(FixedBillPayment $payment, ?string $motivo = null): FixedBillPayment
    {
        $payment->update([
            'status' => FixedBillPaymentStatus::Skipped,
            'notes' => $motivo,
        ]);

        return $payment;
    }

    /**
     * Rotina diária completa: gera o mês corrente e marca os atrasos.
     *
     * @return array{gerados: int, vencidos: int}
     */
    public function runDailyMaintenance(?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::now();

        $gerados = $this->generateForMonth($hoje->year, $hoje->month);

        // Antes de marcar atraso: a conta no cartão que vence hoje é lançada na fatura e fica paga, não atrasada.
        $this->postDueCardCharges($hoje);

        return [
            'gerados' => $gerados,
            'vencidos' => $this->markOverdue($hoje),
        ];
    }

    /**
     * Notifica quem vai ter uma conta fixa vencendo daqui a
     * `cerne.notifications.days_before_due` dias.
     *
     * @return int quantas notificações foram enviadas
     */
    public function notifyUpcomingDueDates(?CarbonImmutable $hoje = null, ?int $diasAntes = null): int
    {
        $hoje ??= CarbonImmutable::now();
        $alvo = $hoje->addDays($diasAntes ?? config('cerne.notifications.days_before_due'))->toDateString();
        $notificados = 0;

        FixedBillPayment::withoutProfileScope()
            ->where('status', FixedBillPaymentStatus::Pending)
            // Parcela de dívida já tem o seu próprio aviso (DebtReminderService): sem isto a pessoa receberia dois por vencimento.
            ->whereNull('debt_installment_id')
            ->whereDate('due_date', $alvo)
            ->with(['fixedBill' => fn ($q) => $q
                ->withoutGlobalScope(ProfileScope::class)
                ->withoutGlobalScope(MemberPrivacyScope::class)])
            ->chunkById(200, function ($vencimentos) use (&$notificados): void {
                foreach ($vencimentos as $pagamento) {
                    if ($pagamento->fixedBill === null) {
                        continue;
                    }

                    foreach ($this->recipientsFor($pagamento->fixedBill) as $user) {
                        if ($this->alreadyNotifiedToday($user, FixedBillDueSoon::class, 'fixed_bill_payment_id', $pagamento->id)) {
                            continue;
                        }

                        $user->notify(FixedBillDueSoon::forPayment($pagamento));
                        $notificados++;
                    }

                    // Quem acompanha as finanças da casa (os filhos): só o que não é privado e das pessoas que cada um acompanha.
                    $notificados += app(FamilyNotifier::class)->billDueSoon($pagamento);
                }
            });

        return $notificados;
    }

    /**
     * Réplica manual da lógica de MemberPrivacyScope pra FixedBill — sem
     * ProfileContext ativo aqui (é o cron), o escopo global não tem como
     * decidir isso sozinho.
     *
     * @return Collection<int, \App\Models\User>
     */
    private function recipientsFor(FixedBill $bill): Collection
    {
        if ($bill->member_id === null || ! $bill->is_private) {
            return FinancialProfile::find($bill->profile_id)
                ?->activeMembers()->whereNotNull('user_id')->with('user')->get()
                ->pluck('user')->filter()->values() ?? collect();
        }

        return collect([ProfileMember::find($bill->member_id)?->user])->filter();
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

    /**
     * Lança na fatura do cartão as contas fixas de CARTÃO que já venceram e seguem em aberto.
     *
     * Regras que não se quebram:
     *  - Só conta de valor FIXO: a de valor variável (luz, água) espera a pessoa informar o valor em "Pagar" (que também vai para a fatura).
     *  - Idempotente por UPDATE condicional: o vencimento é "reivindicado" (em aberto -> pago) e só quem conseguiu muda a linha lança a compra.
     *    O cron, a criação da conta e outra aba podem chegar juntos; `exists()` seguido de criação perderia a corrida (regra 4).
     *  - Cada vencimento é lançado na fatura que recebe compras daquela data (a "vigente" para ele); se essa fatura já não aceita compra
     *    (fechada, paga, vencida), cai na do ciclo seguinte, como uma compra feita agora cairia.
     *  - Um vencimento que falha (cartão sem fatura possível, erro de banco) não derruba os outros: fica em aberto para a próxima rodada.
     *
     * @return int quantos vencimentos foram lançados
     */
    public function postDueCardCharges(?CarbonImmutable $hoje = null, ?FixedBill $apenas = null): int
    {
        $hoje ??= CarbonImmutable::now();
        $lancados = 0;

        $query = FixedBill::withoutProfileScope()
            ->where('is_active', true)
            ->where('is_variable', false)
            ->whereNotNull('credit_card_id')
            ->whereNotNull('category_id');

        if ($apenas !== null) {
            $query->whereKey($apenas->id);
        }

        $query->chunkById(200, function ($contas) use ($hoje, &$lancados): void {
            foreach ($contas as $conta) {
                $cartao = $this->activeCard($conta);

                if ($cartao === null) {
                    continue;
                }

                $vencimentos = FixedBillPayment::withoutProfileScope()
                    ->where('fixed_bill_id', $conta->id)
                    ->whereIn('status', [FixedBillPaymentStatus::Pending->value, FixedBillPaymentStatus::Overdue->value])
                    ->whereDate('due_date', '<=', $hoje->toDateString())
                    ->orderBy('due_date')
                    ->get();

                foreach ($vencimentos as $vencimento) {
                    try {
                        if ($this->postCardCharge($conta, $vencimento, $cartao)) {
                            $lancados++;
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }
        });

        return $lancados;
    }

    private function postCardCharge(FixedBill $conta, FixedBillPayment $vencimento, CreditCard $cartao): bool
    {
        return DB::transaction(function () use ($conta, $vencimento, $cartao): bool {
            $valor = Money::parse($conta->amount);
            $data = CarbonImmutable::parse($vencimento->due_date)->startOfDay();

            $reivindicou = FixedBillPayment::withoutProfileScope()
                ->whereKey($vencimento->id)
                ->whereIn('status', [FixedBillPaymentStatus::Pending->value, FixedBillPaymentStatus::Overdue->value])
                ->update([
                    'status' => FixedBillPaymentStatus::Paid->value,
                    'amount_paid' => $valor,
                    'paid_at' => $data->toDateTimeString(),
                ]) === 1;

            if (! $reivindicou) {
                return false;
            }

            $despesa = $this->launchOnCard($conta, $cartao, $valor, $data, null);

            FixedBillPayment::withoutProfileScope()->whereKey($vencimento->id)->update(['expense_id' => $despesa->id, 'expense_generated' => true]);

            return true;
        });
    }

    /** O cartão da conta fixa, quando está em uso: existe, está ativo e é do mesmo perfil. Sem escopo de perfil porque a rotina do cron não tem perfil ativo. */
    private function activeCard(FixedBill $conta): ?CreditCard
    {
        if ($conta->credit_card_id === null) {
            return null;
        }

        $cartao = CreditCard::withoutProfileScope()->find($conta->credit_card_id);

        return $cartao !== null && $cartao->is_active && $cartao->profile_id === $conta->profile_id ? $cartao : null;
    }

    /** Cria a compra na fatura do cartão. A despesa herda a privacidade da conta fixa e o total da fatura é refeito pela soma no banco. */
    private function launchOnCard(FixedBill $conta, CreditCard $cartao, string $valor, CarbonImmutable $data, ?string $userId): ExpenseRecord
    {
        $fatura = $this->invoiceForCharge($cartao, $data);

        $despesa = ExpenseRecord::create([
            'profile_id' => $conta->profile_id,
            'member_id' => $conta->member_id,
            'description' => $conta->name,
            'necessity' => $conta->necessity ?? Necessity::Essential,
            'category_id' => $conta->category_id,
            'subcategory_id' => $conta->subcategory_id,
            'amount' => $valor,
            'expense_date' => $data,
            'credit_card_id' => $cartao->id,
            'credit_card_invoice_id' => $fatura->id,
            'is_private' => $conta->is_private,
            'created_by_user_id' => $userId ?? $conta->profile->owner_user_id,
        ]);

        app(InvoiceService::class)->recalculateTotal($fatura);

        return $despesa;
    }

    /** A fatura que recebe a cobrança desta data; se ela já não aceita compra, a do ciclo seguinte. */
    private function invoiceForCharge(CreditCard $cartao, CarbonImmutable $data): CreditCardInvoice
    {
        $faturas = app(InvoiceService::class);
        $fatura = $faturas->invoiceForPurchase($cartao, $data);

        for ($i = 0; $i < 3 && ! $fatura->status->acceptsNewExpenses(); $i++) {
            $proxima = CarbonImmutable::create($fatura->year, $fatura->month, 1)->addMonth();
            $fatura = $faturas->ensureInvoice($cartao, $proxima->year, $proxima->month);
        }

        return $fatura;
    }
}
