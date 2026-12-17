<?php

namespace App\Models;

use App\Enums\FixedBillPaymentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToProfile;
use App\Models\Concerns\InvalidatesDashboard;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O vencimento concreto de uma conta fixa num mês.
 *
 * Não usa RespectsMemberPrivacy: herda a privacidade da conta que o
 * originou, e as telas sempre chegam aqui a partir dela.
 */
#[Fillable([
    'profile_id', 'fixed_bill_id', 'debt_installment_id', 'year', 'month', 'due_date',
    'amount_paid', 'expected_amount', 'status', 'paid_at', 'expense_id', 'expense_generated', 'notes',
])]
class FixedBillPayment extends Model
{
    use Auditable, BelongsToProfile, InvalidatesDashboard, HasFactory, HasUuids, \App\Models\Concerns\VisibleToFamily;

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'due_date' => 'date',
            'amount_paid' => 'decimal:2',
            'expected_amount' => 'decimal:2',
            'paid_at' => 'date',
            'expense_generated' => 'boolean',
            'status' => FixedBillPaymentStatus::class,
        ];
    }

    protected static function booted(): void
    {
        // Herda a privacidade do pai (do cartão, da conta) para quem opera dentro de um perfil (ver o escopo).
        static::addGlobalScope(new \App\Models\Scopes\ParentPrivacyScope('fixedBill'));
    }

    public function fixedBill(): BelongsTo
    {
        return $this->belongsTo(FixedBill::class);
    }

    /** A despesa que quitou este vencimento: a que "Pagar" gerou ou o lançamento do extrato conciliado (nula no histórico antigo). */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(ExpenseRecord::class, 'expense_id');
    }

    /** Ainda pesa no mês: pendente ou vencida. */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status', [
            FixedBillPaymentStatus::Pending,
            FixedBillPaymentStatus::Overdue,
        ]);
    }

    public function scopeForPeriod(Builder $query, int $year, int $month): Builder
    {
        return $query->where('year', $year)->where('month', $month);
    }

    /** Vence nos próximos N dias — alimenta os alertas da Visão Geral. */
    public function scopeDueWithin(Builder $query, int $dias): Builder
    {
        return $query->outstanding()
            ->whereDate('due_date', '>=', now()->toDateString())
            ->whereDate('due_date', '<=', now()->addDays($dias)->toDateString());
    }

    /** A parcela da dívida que este vencimento espelha (só nas contas fixas que nasceram de uma dívida). */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(DebtInstallment::class, 'debt_installment_id');
    }

    /**
     * Valor a considerar: o pago, se houver; senão o previsto deste vencimento (a parcela da dívida, que muda de mês a mês); senão o da conta.
     * Conta variável sem pagamento é só estimativa.
     */
    public function effectiveAmount(): string
    {
        return $this->amount_paid ?? $this->expected_amount ?? $this->fixedBill->amount;
    }

    public function isPaid(): bool
    {
        return $this->status === FixedBillPaymentStatus::Paid;
    }
}
