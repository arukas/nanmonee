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
 * @property bool $expiry_reminders_enabled
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereAnnouncementEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereChatId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereDailyEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereExpiryRemindersEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereQuotaAlertsEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereTelegramUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramBinding whereVersion($value)
 * @mixin \Eloquent
 */
#[Fillable(['user_id', 'telegram_user_id', 'chat_id', 'daily_enabled', 'announcement_enabled', 'quota_alerts_enabled', 'expiry_reminders_enabled', 'version'])]
class TelegramBinding extends Model
{
    public const array NOTIFICATION_PREFERENCES = [
        TelegramDelivery::KIND_DAILY => ['column' => 'daily_enabled', 'label' => '日报'],
        TelegramDelivery::KIND_ANNOUNCEMENT => ['column' => 'announcement_enabled', 'label' => '公告'],
        TelegramDelivery::KIND_QUOTA_ALERT => ['column' => 'quota_alerts_enabled', 'label' => '流量预警'],
        TelegramDelivery::KIND_EXPIRY_REMINDER => ['column' => 'expiry_reminders_enabled', 'label' => '到期提醒'],
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allows(string $kind): bool
    {
        $preference = self::NOTIFICATION_PREFERENCES[$kind] ?? null;

        return $preference !== null && (bool) $this->getAttribute($preference['column']);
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
            'expiry_reminders_enabled' => 'boolean',
            'version' => 'integer',
        ];
    }
}
