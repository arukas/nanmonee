<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $credential_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\MemberCredential $credential
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereCredentialId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredentialOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['credential_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class MemberCredentialOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(MemberCredential::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
