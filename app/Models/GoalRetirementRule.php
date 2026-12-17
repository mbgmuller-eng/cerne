<?php

namespace App\Models;

use App\Enums\RetirementCostSource;
use App\Enums\RetirementRateSource;
use App\Models\Concerns\BelongsToProfile;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Regra de aposentadoria de um objetivo (ver RetirementGoalService). Sempre lida pelo objetivo, que já respeita o perfil e a privacidade
 * do casal: nenhuma tela lista estas linhas direto.
 */
#[Fillable([
    'profile_id', 'goal_id', 'cost_source', 'manual_cost', 'extra_percent', 'rate_source', 'manual_monthly_rate',
    'tax_percent', 'safety_percent', 'base_cost', 'base_cost_at', 'monthly_rate', 'computed_at',
])]
class GoalRetirementRule extends Model
{
    use BelongsToProfile, HasUuids;

    /** A regra herda a privacidade do objetivo: quem não enxerga o objetivo (privado do cônjuge) não enxerga a regra, nem na cópia dos dados. */
    protected static function booted(): void
    {
        static::addGlobalScope(new \App\Models\Scopes\ParentPrivacyScope('goal'));
    }

    protected function casts(): array
    {
        return [
            'cost_source' => RetirementCostSource::class,
            'rate_source' => RetirementRateSource::class,
            'manual_cost' => 'decimal:2',
            'extra_percent' => 'decimal:2',
            'manual_monthly_rate' => 'decimal:4',
            'tax_percent' => 'decimal:2',
            'safety_percent' => 'decimal:2',
            'base_cost' => 'decimal:2',
            'base_cost_at' => 'datetime',
            'monthly_rate' => 'decimal:4',
            'computed_at' => 'datetime',
        ];
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }
}
