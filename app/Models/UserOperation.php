<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User|null $actor
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['user_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class UserOperation extends Model
{
    public const ?string UPDATED_AT = null;

    public static function snapshot(User $user): array
    {
        return $user->only(['is_admin', 'is_active', 'must_change_password', 'auth_version']);
    }

    public static function record(User $user, ?User $actor, string $action, ?array $before): void
    {
        self::create([
            'user_id' => $user->id, 'actor_id' => $actor?->id, 'action' => $action,
            'values_before' => $before, 'values_after' => self::snapshot($user),
        ]);
    }

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
