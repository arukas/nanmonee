<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $bot_id
 * @property string|null $bot_username
 * @property string|null $bot_name
 * @property string|null $token
 * @property string|null $webhook_secret
 * @property string|null $webhook_url
 * @property bool $is_enabled
 * @property string $daily_report_time
 * @property int|null $announcement_chat_id
 * @property string|null $announcement_chat_title
 * @property string|null $announcement_chat_type
 * @property int $version
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property string|null $last_error_code
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereAnnouncementChatId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereAnnouncementChatTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereAnnouncementChatType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereBotId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereBotName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereBotUsername($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereDailyReportTime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereIsEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereLastErrorCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereWebhookSecret($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSetting whereWebhookUrl($value)
 * @mixin \Eloquent
 */
#[Fillable([
    'bot_id', 'bot_username', 'bot_name', 'token', 'webhook_secret', 'webhook_url',
    'is_enabled', 'daily_report_time', 'announcement_chat_id', 'announcement_chat_title',
    'announcement_chat_type', 'version', 'verified_at', 'last_error_code',
])]
#[Hidden(['token', 'webhook_secret'])]
class TelegramSetting extends Model
{
    public const string DAILY_REPORT_TIME = '00:00';

    public static function current(): self
    {
        return static::query()->firstOrCreate(
            ['id' => 1],
            ['is_enabled' => false, 'daily_report_time' => self::DAILY_REPORT_TIME, 'version' => 1],
        );
    }

    public function hasToken(): bool
    {
        return is_string($this->token) && $this->token !== '';
    }

    public function isVerified(): bool
    {
        return $this->bot_id !== null && $this->verified_at !== null;
    }

    public function webhookUrl(): string
    {
        $path = config('telegram.webhook_path');
        $base = config('telegram.webhook_base_url');

        return is_string($base) && trim($base) !== '' ? rtrim(trim($base), '/').'/'.ltrim($path, '/') : url($path);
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
            'announcement_chat_id' => 'integer',
            'is_enabled' => 'boolean',
            'version' => 'integer',
            'verified_at' => 'datetime',
            'token' => 'encrypted',
            'webhook_secret' => 'encrypted',
        ];
    }
}
