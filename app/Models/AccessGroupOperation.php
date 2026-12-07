<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $access_group_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\AccessGroup $accessGroup
 * @property-read \App\Models\User $actor
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereAccessGroupId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroupOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['access_group_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class AccessGroupOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function accessGroup(): BelongsTo
    {
        return $this->belongsTo(AccessGroup::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
