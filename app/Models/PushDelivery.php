<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Uma tentativa de entrega de push a um aparelho. Só dado técnico: ver a migração. */
#[Fillable(['user_id', 'kind', 'status', 'service', 'http_status', 'reason'])]
class PushDelivery extends Model
{
    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
