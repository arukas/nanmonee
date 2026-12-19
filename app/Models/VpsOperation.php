<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $vps_id
 * @property int|null $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User|null $actor
 * @property-read \App\Models\Vps $vps
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereValuesBefore($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VpsOperation whereVpsId($value)
 * @mixin \Eloquent
 */
#[Fillable(['vps_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class VpsOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function vps(): BelongsTo
    {
        return $this->belongsTo(Vps::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
