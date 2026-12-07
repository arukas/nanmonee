<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property int|null $telegram_user_id
 * @property int|null $chat_id
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $scanned_at
 * @property \Illuminate\Support\Carbon|null $used_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereChatId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereScannedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereTelegramUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereUsedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBindingTicket whereUserId($value)
 * @mixin \Eloquent
 */
#[Fillable(['user_id', 'token_hash', 'telegram_user_id', 'chat_id', 'expires_at', 'scanned_at', 'used_at'])]
class TelegramBindingTicket extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isScanned(): bool
    {
        return $this->scanned_at !== null;
    }

    public function isPending(): bool
    {
        return $this->used_at === null && ! $this->isExpired();
    }

    public function maskedTelegramId(): ?string
    {
        return $this->telegram_user_id === null ? null : TelegramBinding::maskId($this->telegram_user_id);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'chat_id' => 'integer',
            'expires_at' => 'datetime',
            'scanned_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
