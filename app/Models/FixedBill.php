<?php

namespace App\Models;

use App\Enums\Necessity;
use App\Enums\RecurrenceType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToProfile;
use App\Models\Concerns\RespectsMemberPrivacy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'profile_id', 'member_id', 'name', 'amount', 'due_day', 'recurrence', 'due_weekday',
    'due_month', 'bank_account_id', 'credit_card_id', 'necessity', 'category_id', 'subcategory_id',
    'is_variable', 'is_active', 'notes', 'is_private', 'debt_id', 'auto_ended_at', 'starts_on', 'interval_count',
])]
class FixedBill extends Model
{
    use Auditable, BelongsToProfile, HasFactory, HasUuids, RespectsMemberPrivacy, \App\Models\Concerns\VisibleToFamily;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_day' => 'integer',
            'recurrence' => RecurrenceType::class,
            'due_weekday' => 'integer',
            'due_month' => 'integer',
            'necessity' => Necessity::class,
            'is_variable' => 'boolean',
            'is_active' => 'boolean',
            'is_private' => 'boolean',
            'auto_ended_at' => 'datetime',
            'starts_on' => 'date',
            'interval_count' => 'integer',
        ];
    }

    /** A dívida que gera esta conta (nula nas contas cadastradas à mão). */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class, 'debt_id');
    }

    /** Conta que espelha as parcelas de uma dívida: o valor, o vencimento e o pagamento seguem a parcela. */
    public function isFromDebt(): bool
    {
        return $this->debt_id !== null;
    }

    public function creditCard(): BelongsTo
    {
        return $this->belongsTo(CreditCard::class, 'credit_card_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(ProfileMember::class, 'member_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseSubcategory::class, 'subcategory_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(FixedBillPayment::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Todas as datas de vencimento desta conta que caem numa competência.
     *
     * Mensal e anual: no máximo uma. Semanal: normalmente 4, às vezes 5 —
     * é por isso que a idempotência de FixedBillPayment é por due_date, não
     * mais por (ano, mês) sozinho (ver migration 2026_08_25_100001). "A cada N
     * meses" cai no dia da conta a cada N meses contados do mês em que ela
     * começa; "a cada N dias" conta de N em N dias a partir do primeiro
     * vencimento (starts_on).
     *
     * Nada antes do mês em que a conta começa (starts_on): abrir um mês
     * passado na tela não pode inventar vencimento de uma conta que ainda
     * não existia.
     *
     * @return list<CarbonImmutable>
     */
    public function occurrencesInMonth(int $year, int $month): array
    {
        $datas = match ($this->recurrence) {
            RecurrenceType::Monthly => [$this->dayInMonth($year, $month, $this->due_day)],
            RecurrenceType::Annual => $this->due_month === $month
                ? [$this->dayInMonth($year, $month, $this->due_day)]
                : [],
            RecurrenceType::Weekly => $this->weeklyOccurrences($year, $month),
            RecurrenceType::EveryMonths => $this->everyMonthsOccurrences($year, $month),
            RecurrenceType::EveryDays => $this->everyDaysOccurrences($year, $month),
        };

        if ($this->starts_on === null) {
            return $datas;
        }

        $inicio = CarbonImmutable::parse($this->starts_on)->startOfMonth();

        return array_values(array_filter($datas, fn (CarbonImmutable $d) => $d->greaterThanOrEqualTo($inicio)));
    }

    /** O rótulo da recorrência já com o "N": "Mensal", "A cada 8 meses", "A cada 45 dias". */
    public function recurrenceLabel(): string
    {
        $n = (int) $this->interval_count;

        return match ($this->recurrence) {
            RecurrenceType::EveryMonths => 'A cada '.$n.' '.($n === 1 ? 'mês' : 'meses'),
            RecurrenceType::EveryDays => 'A cada '.$n.' '.($n === 1 ? 'dia' : 'dias'),
            default => $this->recurrence->label(),
        };
    }

    /** @return list<CarbonImmutable> */
    private function everyMonthsOccurrences(int $year, int $month): array
    {
        if ($this->starts_on === null || ! $this->interval_count || $this->due_day === null) {
            return [];
        }

        $inicio = CarbonImmutable::parse($this->starts_on);
        $meses = ($year * 12 + $month) - ($inicio->year * 12 + $inicio->month);

        return $meses >= 0 && $meses % $this->interval_count === 0
            ? [$this->dayInMonth($year, $month, $this->due_day)]
            : [];
    }

    /** @return list<CarbonImmutable> */
    private function everyDaysOccurrences(int $year, int $month): array
    {
        if ($this->starts_on === null || ! $this->interval_count) {
            return [];
        }

        $primeiro = CarbonImmutable::parse($this->starts_on)->startOfDay();
        $inicioDoMes = CarbonImmutable::create($year, $month, 1)->startOfDay();
        $fimDoMes = $inicioDoMes->endOfMonth();
        $passo = $this->interval_count;

        // Pula direto para o primeiro vencimento que não é anterior ao mês, sem andar de N em N desde o começo.
        $atras = (int) $primeiro->diffInDays($inicioDoMes, false);
        $saltos = $atras > 0 ? intdiv($atras + $passo - 1, $passo) : 0;
        $data = $primeiro->addDays($saltos * $passo);

        $datas = [];

        while ($data->lessThanOrEqualTo($fimDoMes)) {
            $datas[] = $data;
            $data = $data->addDays($passo);
        }

        return $datas;
    }

    /**
     * Cai no último dia do mês quando due_day não existe nele (conta que
     * vence dia 31 não tem dia 31 em fevereiro) — mesma regra do
     * fechamento de cartão (ver CreditCard::dayInMonth).
     */
    private function dayInMonth(int $year, int $month, int $day): CarbonImmutable
    {
        $primeiro = CarbonImmutable::create($year, $month, 1);

        return $primeiro->setDay(min($day, $primeiro->daysInMonth))->startOfDay();
    }

    /** @return list<CarbonImmutable> */
    private function weeklyOccurrences(int $year, int $month): array
    {
        $primeiro = CarbonImmutable::create($year, $month, 1);
        $ocorrencias = [];

        for ($dia = 1; $dia <= $primeiro->daysInMonth; $dia++) {
            $data = $primeiro->setDay($dia);

            if ($data->dayOfWeek === $this->due_weekday) {
                $ocorrencias[] = $data->startOfDay();
            }
        }

        return $ocorrencias;
    }
}
