<?php

namespace App\Models;

use App\Casts\Sensitive;
use App\Enums\ActivityType;
use App\Enums\WishIntent;
use App\Enums\WishStart;
use App\Models\Concerns\BelongsToProfile;
use App\Models\Concerns\IsPersonalHealthData;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Uma atividade que a pessoa quer voltar a fazer, começar ou fazer no futuro: quando pode começar e como ela gostaria que fosse. O plano mostra
 * onde caberia, propõe quando chega a hora e só põe na semana depois que a pessoa aceita (`started_on`). Só ela vê.
 */
#[Fillable([
    'profile_id', 'member_id', 'activity', 'custom_name', 'intent', 'times_per_week', 'minutes', 'weekday', 'start_when', 'start_on', 'start_weeks',
    'reason', 'history', 'cleared_on', 'cleared_by', 'started_on', 'is_active',
])]
class ActivityWish extends Model
{
    use BelongsToProfile, HasUuids, IsPersonalHealthData;

    protected function casts(): array
    {
        return [
            'activity' => ActivityType::class, 'intent' => WishIntent::class, 'start_when' => WishStart::class,
            'custom_name' => Sensitive::class, 'reason' => Sensitive::class, 'history' => Sensitive::class, 'cleared_by' => Sensitive::class,
            'times_per_week' => 'integer', 'minutes' => 'integer', 'weekday' => 'integer', 'start_weeks' => 'integer',
            'start_on' => 'date', 'cleared_on' => 'date', 'started_on' => 'date', 'is_active' => 'boolean',
        ];
    }

    public function name(): string
    {
        return $this->activity === ActivityType::Other && $this->custom_name ? $this->custom_name : $this->activity->label();
    }

    /** Já está na semana. */
    public function isStarted(): bool
    {
        return $this->started_on !== null;
    }
}
