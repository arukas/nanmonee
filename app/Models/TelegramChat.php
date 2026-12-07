<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramChat newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramChat newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramChat query()
 * @mixin \Eloquent
 */
#[Fillable([
    'chat_id', 'type', 'title', 'username', 'bot_status', 'can_post_messages',
    'migrated_to_chat_id', 'source', 'last_event_at', 'last_checked_at', 'last_error_code',
])]
class TelegramChat extends Model
{
    public const string TYPE_GROUP = 'group';

    public const string TYPE_SUPERGROUP = 'supergroup';

    public const string TYPE_CHANNEL = 'channel';

    public const string TYPE_UNKNOWN = 'unknown';

    public const string STATUS_CREATOR = 'creator';

    public const string STATUS_ADMINISTRATOR = 'administrator';

    public const string STATUS_MEMBER = 'member';

    public const string STATUS_RESTRICTED = 'restricted';

    public const string STATUS_LEFT = 'left';

    public const string STATUS_KICKED = 'kicked';

    public const string STATUS_UNKNOWN = 'unknown';

    /**
     * A target can be selected only while the Bot is an administrator. A
     * channel additionally grants posting explicitly; groups do not have that
     * field and must not be treated as restricted when it is absent.
     */
    public function isUsable(): bool
    {
        if (! in_array($this->bot_status, [self::STATUS_CREATOR, self::STATUS_ADMINISTRATOR], true)) {
            return false;
        }

        return $this->type !== self::TYPE_CHANNEL || $this->can_post_messages;
    }

    public function isSelected(TelegramSetting $settings): bool
    {
        return $settings->announcement_chat_id !== null
            && $settings->announcement_chat_id === $this->chat_id;
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_GROUP => '群组',
            self::TYPE_SUPERGROUP => '超级群',
            self::TYPE_CHANNEL => '频道',
            default => '未知',
        };
    }

    public function botStatusLabel(): string
    {
        return match ($this->bot_status) {
            self::STATUS_CREATOR => '创建者',
            self::STATUS_ADMINISTRATOR => '管理员',
            self::STATUS_MEMBER => '成员',
            self::STATUS_RESTRICTED => '受限',
            self::STATUS_LEFT => '已离开',
            self::STATUS_KICKED => '已移除',
            default => '未核验',
        };
    }

    public function displayName(): string
    {
        if (is_string($this->title) && $this->title !== '') {
            return $this->title;
        }

        return (string) $this->chat_id;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'can_post_messages' => 'boolean',
            'migrated_to_chat_id' => 'integer',
            'last_event_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }
}
