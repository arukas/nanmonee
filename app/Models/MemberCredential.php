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
 * @property array<array-key, mixed>|null $subscription_formats
 * @property string|null $age_public_key
 * @property bool $substore_encrypted
 * @property int $settings_version
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereAgePublicKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereConnectionRotatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereConnectionUuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereConnectionVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSettingsVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionFormats($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionRotatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubscriptionVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereSubstoreEncrypted($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberCredential whereUserId($value)
 * @mixin \Eloquent
 */
#[Hidden(['connection_uuid', 'subscription_token', 'subscription_token_hash'])]
class MemberCredential extends Model
{
    public const array FORMAT_LABELS = ['mihomo' => 'Clash 明文', 'mihomo-age' => 'Clash age 加密', 'sing-box' => 'sing-box', 'qx' => 'Quantumult X', 'v2rayn' => 'v2rayN', 'shadowrocket' => 'Shadowrocket（小火箭）', 'sub-store' => 'Sub-Store'];

    public function allowsFormat(string $format): bool
    {
        return in_array($format, $this->subscription_formats ?? ['mihomo', 'sing-box', 'qx', 'v2rayn', 'shadowrocket'], true);
    }

    public function channelToken(string $format): string
    {
        // A Sub-Store link issued for ciphertext must never authorize a plaintext download.
        $mode = $format === 'sub-store' && ! $this->substore_encrypted ? 'plain' : 'age';

        return hash_hmac('sha256', "subscription/$format/$mode/".$this->subscription_token_hash, config('app.key'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'subscription_formats' => 'array',
            'substore_encrypted' => 'boolean',
            'settings_version' => 'integer',
            'connection_uuid' => 'encrypted',
            'subscription_token' => 'encrypted',
            'connection_version' => 'integer',
            'subscription_version' => 'integer',
            'connection_rotated_at' => 'datetime',
            'subscription_rotated_at' => 'datetime',
        ];
    }
}
