<?php

namespace App\Models;

use App\Enums\AllocationAssetClass;
use App\Enums\AssetClass;
use App\Enums\InvestmentSector;
use App\Enums\PortfolioDisplayGroup;
use App\Enums\RecordSource;
use App\Enums\ReserveType;
use App\Enums\ReturnRateType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToProfile;
use App\Models\Concerns\HasBadgeInitials;
use App\Models\Concerns\InvalidatesDashboard;
use App\Models\Concerns\RespectsMemberPrivacy;
use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'profile_id', 'member_id', 'sector', 'asset_class', 'reserve_type', 'ticker', 'name', 'institution',
    'currency', 'native_amount', 'invested_native', 'realized_native', 'current_amount', 'invested_amount', 'realized_amount', 'average_price', 'quantity', 'current_price', 'price_date', 'purchase_date',
    'maturity_date', 'return_rate', 'return_rate_type', 'fund_cnpj', 'broker_account_id', 'source',
    'external_asset_id', 'is_locked_by_sync', 'is_active', 'notes', 'source_document_id',
    'created_by_user_id', 'is_private',
])]
class InvestmentRecord extends Model
{
    use Auditable, BelongsToProfile, HasBadgeInitials, InvalidatesDashboard, HasFactory, HasUuids, RespectsMemberPrivacy, \App\Models\Concerns\VisibleToFamily;

    protected function casts(): array
    {
        return [
            'sector' => InvestmentSector::class,
            'asset_class' => AssetClass::class,
            'reserve_type' => ReserveType::class,
            'return_rate_type' => ReturnRateType::class,
            'source' => RecordSource::class,
            'current_amount' => 'decimal:2',
            'native_amount' => 'decimal:10',
            'invested_native' => 'decimal:10',
            'realized_native' => 'decimal:10',
            'realized_amount' => 'decimal:2',
            'invested_amount' => 'decimal:2',
            'average_price' => 'decimal:6',
            'quantity' => 'decimal:6',
            'current_price' => 'decimal:6',
            'price_date' => 'date',
            'purchase_date' => 'date',
            'maturity_date' => 'date',
            'is_locked_by_sync' => 'boolean',
            'is_active' => 'boolean',
            'is_private' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // A moeda é consequência da classe do ativo (USDT, BTC, ETH ou real): nunca se informa à parte, para os dois não divergirem.
        static::saving(function (self $registro): void {
            $registro->currency = $registro->asset_class?->currency() ?? 'BRL';
        });
    }

    /** Guardado em USDT, BTC ou ETH: `native_amount` é a quantidade e `current_amount` o valor do dia em reais. */
    public function isForeignCurrency(): bool
    {
        return $this->asset_class?->isForeignCurrency() ?? false;
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(ProfileMember::class, 'member_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InvestmentTransaction::class, 'investment_id')->orderByDesc('operation_date');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(InvestmentSnapshot::class, 'investment_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForReserve(Builder $query, ReserveType $type): Builder
    {
        return $query->where('reserve_type', $type);
    }

    /**
     * Grupo de exibição na "Carteira por setor" — mais fino que `sector`
     * (que empilha quase tudo em renda fixa/variável). Reserva vem
     * antes de tudo (é o que o reserve_type diz, não a classe do
     * ativo); Previdência tem grupo próprio (é `sector = retirement`,
     * mas checado pela classe pra não depender de manter os dois
     * sincronizados); o resto segue AssetClass::allocationClass() — as
     * mesmas 6 classes com meta recomendada, mais Internacional, que
     * existe na carteira mas não tem meta.
     */
    public function displayGroup(): PortfolioDisplayGroup
    {
        if ($this->reserve_type === ReserveType::Paz) {
            return PortfolioDisplayGroup::ReservaPaz;
        }

        if ($this->reserve_type === ReserveType::Oportunidade) {
            return PortfolioDisplayGroup::ReservaOportunidade;
        }

        if ($this->asset_class === AssetClass::Previdencia) {
            return PortfolioDisplayGroup::Retirement;
        }

        return match ($this->asset_class->allocationClass()) {
            AllocationAssetClass::FixedIncome => PortfolioDisplayGroup::FixedIncome,
            AllocationAssetClass::Funds => PortfolioDisplayGroup::Funds,
            AllocationAssetClass::EquitiesFiis => PortfolioDisplayGroup::EquitiesFiis,
            AllocationAssetClass::DigitalAssets => PortfolioDisplayGroup::DigitalAssets,
            AllocationAssetClass::FxCurrencies => PortfolioDisplayGroup::FxCurrencies,
            AllocationAssetClass::Etfs => PortfolioDisplayGroup::Etfs,
            AllocationAssetClass::International => PortfolioDisplayGroup::International,
            null => PortfolioDisplayGroup::Other,
        };
    }

    /**
     * Registro vindo do Open Finance é somente leitura até o usuário
     * destravar; a partir daí vira manual e para de ser sobrescrito
     * (seção 11 da especificação).
     */
    public function isReadOnly(): bool
    {
        return $this->source->isReadOnlyByDefault() && ! $this->is_locked_by_sync;
    }

    /** Ativo negociado em cotas (ação, FII, ETF...) com posição aberta: tem preço médio e cotação. */
    public function hasPosition(): bool
    {
        return $this->asset_class->hasQuantity() && $this->quantity !== null && bccomp($this->quantity, '0', 6) > 0;
    }

    /**
     * Ativo que negocia em cotas mas ainda não tem a quantidade informada (cadastrado só pelo valor total).
     * Quem já negociou e zerou a posição não entra aqui: para esse o caminho é comprar de novo. A listagem
     * carrega `transactions_count` (withCount) para não consultar ativo a ativo.
     */
    public function needsQuantity(): bool
    {
        if (! $this->asset_class->hasQuantity() || ($this->quantity !== null && bccomp($this->quantity, '0', 6) > 0)) {
            return false;
        }

        // Em modo estrito, ler um atributo que não veio da consulta lança erro: confere antes.
        $negociacoes = array_key_exists('transactions_count', $this->attributes)
            ? (int) $this->attributes['transactions_count']
            : $this->transactions()->count();

        return $negociacoes === 0;
    }

    /**
     * Ganho ou perda: valor atual, mais o que já foi resgatado, menos o investido. Sem resgates é o ganho não realizado de sempre.
     * (O nome ficou por causa dos usos antigos; quem tem resgate registrado, como a carteira da Onil, passa a contá-lo.)
     */
    public function unrealizedGain(): string
    {
        if ($this->invested_amount === null) {
            return '0.00';
        }

        return bcsub(bcadd($this->current_amount, $this->realized_amount ?? '0', 2), $this->invested_amount, 2);
    }

    /** Valor atual mais o que já foi resgatado: o ponto de chegada do desempenho desde o início. */
    public function totalReturnAmount(): string
    {
        return bcadd($this->current_amount, $this->realized_amount ?? '0', 2);
    }

    /**
     * Desempenho na moeda de origem (USDT, BTC, ETH): quantidade atual mais resgatada menos a base, em quantidade e em %. Sem a cotação
     * no meio. Nulo quando não há base na moeda.
     *
     * @return array{base: string, gain: string, pct: float}|null
     */
    public function nativePerformance(): ?array
    {
        if ($this->invested_native === null || bccomp($this->invested_native, '0', 10) <= 0 || $this->native_amount === null) {
            return null;
        }

        $ganho = bcsub(bcadd($this->native_amount, $this->realized_native ?? '0', 10), $this->invested_native, 10);

        return ['base' => $this->invested_native, 'gain' => $ganho, 'pct' => round((float) bcmul(bcdiv($ganho, $this->invested_native, 10), '100', 6), 2)];
    }

    public function displayName(): string
    {
        return $this->ticker ? $this->ticker.' · '.$this->name : $this->name;
    }

    /**
     * Cor do selo da instituição, estável por nome — mesma ideia de
     * InsurancePolicy::colorIndexFor(), pra telas que agrupam por
     * instituição (ex.: Investimentos da carteira) sem precisar
     * cadastrar uma paleta por corretora.
     */
    public static function colorIndexFor(string $institutionName, int $paletteSize): int
    {
        return crc32($institutionName) % $paletteSize;
    }

    /** Percentual de ganho sobre o investido — não confundir com return_rate (a taxa contratada). */
    public function gainPercentage(): ?float
    {
        return self::percentageChange($this->invested_amount, $this->totalReturnAmount());
    }

    /**
     * Variação percentual entre dois valores quaisquer — a mesma conta
     * de gainPercentage(), só que generalizada pra comparar dois pontos
     * no tempo em vez de sempre "investido vs atual" (ver
     * FiltersInvestmentGrowth, que usa isto pra "este ano"/"este
     * mês"/"comparar dois meses" a partir de InvestmentSnapshot).
     *
     * null de propósito quando não dá pra calcular (base ausente ou
     * zero/negativa) — a tela mostra "—", nunca um número inventado.
     */
    public static function percentageChange(?string $de, ?string $para): ?float
    {
        if ($de === null || $para === null || bccomp($de, '0', 2) <= 0) {
            return null;
        }

        return (float) Money::percentageOf(bcsub($para, $de, 2), $de);
    }

    /** Dias desde a compra — null se a data não foi informada. */
    public function daysHeld(): ?int
    {
        if ($this->purchase_date === null) {
            return null;
        }

        return (int) ceil($this->purchase_date->diffInDays(now()));
    }

    /**
     * Retorno anualizado real (CAGR), a partir do valor investido e do
     * atual ao longo do tempo decorrido — diferente de return_rate, que é
     * só o texto da taxa contratada ("CDI 102%"), não o resultado de
     * fato. Sem dias corridos ou sem capital investido não há como
     * anualizar.
     */
    public function annualizedReturnPercentage(): ?float
    {
        $dias = $this->daysHeld();

        if ($dias === null || $dias < 1 || $this->invested_amount === null || bccomp($this->invested_amount, '0', 2) <= 0) {
            return null;
        }

        $razao = (float) $this->totalReturnAmount() / (float) $this->invested_amount;

        if ($razao <= 0) {
            return null;
        }

        return (pow($razao, 365 / $dias) - 1) * 100;
    }
}
