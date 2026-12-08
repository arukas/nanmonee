<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $name
 * @property string $prefix
 * @property string $token_hash
 * @property array<array-key, mixed> $scopes
 * @property int $auth_version
 * @property \Carbon\CarbonImmutable $expires_at
 * @property \Carbon\CarbonImmutable|null $last_used_at
 * @property \Carbon\CarbonImmutable|null $revoked_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereAuthVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereLastUsedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken wherePrefix($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereRevokedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereScopes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpToken whereUserId($value)
 * @mixin \Eloquent
 */
#[Hidden(['token_hash'])]
class AdminMcpToken extends Model
{
    public const QUERY = 'query';
    public const MANAGE = 'manage';
    public const SENSITIVE = 'sensitive';
    public const OPERATIONS = 'operations';

    public const SCOPES = [
        self::QUERY => '查询',
        self::MANAGE => '管理',
        self::SENSITIVE => '读取敏感内容',
        self::OPERATIONS => '基础设施运维',
    ];

    public const LIFETIMES = [1, 7, 30, 90, 365];
    public const PREFIX = 'nm_mcp_';
    public const PATTERN = '/\Anm_mcp_[0-9a-f]{64}\z/D';

    public function canRenew(User $owner): bool
    {
        return $this->user_id === $owner->id && $this->auth_version === $owner->auth_version
            && $this->revoked_at === null && $this->expires_at->lt(now()->addDays(3));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param list<string> $scopes */
    public function permits(array $scopes): bool
    {
        return array_diff([self::QUERY, ...$scopes], $this->scopes) === [];
    }

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'auth_version' => 'integer',
            'expires_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
