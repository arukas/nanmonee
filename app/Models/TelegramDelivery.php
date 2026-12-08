<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $bot_id
 * @property string $kind
 * @property string $dedupe_key
 * @property int $chat_id
 * @property int|null $binding_id
 * @property int|null $binding_version
 * @property int|null $setting_version
 * @property string|null $report_date
 * @property int|null $announcement_id
 * @property int|null $announcement_operation_id
 * @property string $text
 * @property string $status
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $last_attempt_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property int|null $telegram_message_id
 * @property string|null $error_code
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $queued_at
 * @property array<array-key, mixed>|null $reply_markup
 * @property int|null $subscription_page
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereAnnouncementId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereAnnouncementOperationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereAttempts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereBindingId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereBindingVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereBotId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereChatId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereDedupeKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereErrorCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereKind($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereLastAttemptAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereQueuedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereReplyMarkup($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereReportDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereSentAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereSettingVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereSubscriptionPage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereTelegramMessageId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereText($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramDelivery whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable([
    'bot_id', 'kind', 'dedupe_key', 'chat_id', 'binding_id', 'binding_version', 'setting_version',
    'report_date', 'announcement_id', 'announcement_operation_id', 'text', 'reply_markup', 'subscription_page', 'status', 'attempts',
    'last_attempt_at', 'sent_at', 'telegram_message_id', 'error_code',
])]
class TelegramDelivery extends Model
{
    public const string STATUS_PENDING = 'pending';

    public const string STATUS_SENDING = 'sending';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_FAILED = 'failed';

    public const string STATUS_UNKNOWN = 'unknown';

    public const string STATUS_CANCELLED = 'cancelled';

    public const string KIND_REPLY = 'reply';

    public const string KIND_DAILY = 'daily';

    public const string KIND_ANNOUNCEMENT = 'announcement';

    public const string KIND_QUOTA_ALERT = 'quota_alert';

    public const string KIND_EXPIRY_REMINDER = 'expiry_reminder';

    public const string KIND_TEST = 'test';

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'chat_id' => 'integer',
            'binding_id' => 'integer',
            'binding_version' => 'integer',
            'setting_version' => 'integer',
            'announcement_id' => 'integer',
            'announcement_operation_id' => 'integer',
            'subscription_page' => 'integer',
            'reply_markup' => 'array',
            'attempts' => 'integer',
            'telegram_message_id' => 'integer',
            'queued_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
