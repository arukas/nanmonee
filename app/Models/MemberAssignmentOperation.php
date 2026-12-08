<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $assignment_id
 * @property int|null $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User|null $actor
 * @property-read \App\Models\MemberAssignment $assignment
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereAssignmentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignmentOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['assignment_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class MemberAssignmentOperation extends Model
{
    public const ?string UPDATED_AT = null;

    public const array RESET_ACTIONS = ['usage_reset', 'auto_reset', 'plan_switched_reset'];

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(MemberAssignment::class, 'assignment_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
