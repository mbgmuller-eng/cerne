<?php

namespace App\Models;

use App\Models\Concerns\BelongsToProfileOrShared;
use App\Support\ProfileContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['profile_id', 'name', 'icon', 'is_default', 'is_active', 'sort_order'])]
class IncomeCategory extends Model
{
    use BelongsToProfileOrShared, HasFactory, HasUuids, \App\Models\Concerns\VisibleToFamily;

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function records(): HasMany
    {
        return $this->hasMany(IncomeRecord::class, 'category_id');
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /**
     * Cria uma categoria de receita sob demanda para o perfil ativo (a mesma ideia de ExpenseSubcategory::createCustom).
     * A tabela não tem índice único por nome, então reaproveita a que já existe com o mesmo nome (padrão do sistema ou do perfil),
     * sem diferenciar maiúscula de minúscula: a pessoa que digita "salário" quer a categoria "Salário", não uma segunda.
     */
    public static function createCustom(string $name): self
    {
        $nome = mb_substr(trim($name), 0, 100);

        $existente = self::query()->where('is_active', true)->whereRaw('LOWER(name) = ?', [mb_strtolower($nome)])->first();

        if ($existente !== null) {
            return $existente;
        }

        return self::create([
            'profile_id' => app(ProfileContext::class)->profileId(),
            'name' => $nome,
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    public function isDeletable(): bool
    {
        return ! $this->is_default;
    }
}
