<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $plan_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\Plan $plan
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation wherePlanId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PlanOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['plan_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class PlanOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'values_before' => 'array',
            'values_after' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
