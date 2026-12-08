<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $telegram_user_id
 * @property int $chat_id
 * @property bool $daily_enabled
 * @property bool $announcement_enabled
 * @property int $version
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property bool $quota_alerts_enabled
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereAnnouncementEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereChatId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereDailyEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereQuotaAlertsEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereTelegramUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereVersion($value)
 * @mixin \Eloquent
 */
#[Fillable(['user_id', 'telegram_user_id', 'chat_id', 'daily_enabled', 'announcement_enabled', 'quota_alerts_enabled', 'version'])]
class TelegramBinding extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allows(string $kind): bool
    {
        return match ($kind) {
            TelegramDelivery::KIND_DAILY => $this->daily_enabled,
            TelegramDelivery::KIND_ANNOUNCEMENT => $this->announcement_enabled,
            TelegramDelivery::KIND_QUOTA_ALERT => $this->quota_alerts_enabled,
            default => false,
        };
    }

    public function maskedTelegramId(): string
    {
        return self::maskId($this->telegram_user_id);
    }

    public static function maskId(int $id): string
    {
        $digits = (string) $id;

        return strlen($digits) <= 4 ? $digits : '…'.substr($digits, -4);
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
            'daily_enabled' => 'boolean',
            'announcement_enabled' => 'boolean',
            'quota_alerts_enabled' => 'boolean',
            'version' => 'integer',
        ];
    }
}
