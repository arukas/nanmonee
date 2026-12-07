<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $connection_uuid
 * @property string $subscription_token
 * @property string $subscription_token_hash
 * @property int $connection_version
 * @property int $subscription_version
 * @property \Illuminate\Support\Carbon $connection_rotated_at
 * @property \Illuminate\Support\Carbon $subscription_rotated_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereConnectionRotatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereConnectionUuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereConnectionVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionRotatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereUserId($value)
 * @mixin \Eloquent
 */
#[Hidden(['connection_uuid', 'subscription_token', 'subscription_token_hash'])]
class MemberCredential extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'connection_uuid' => 'encrypted',
            'subscription_token' => 'encrypted',
            'connection_version' => 'integer',
            'subscription_version' => 'integer',
            'connection_rotated_at' => 'datetime',
            'subscription_rotated_at' => 'datetime',
        ];
    }
}
