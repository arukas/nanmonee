<?php

namespace App\Services\Telegram;

use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\TelegramSettingOperation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Discovers Telegram groups and channels, verifies the Bot's posting rights
 * and owns the single selected announcement target. Discovery never enables a
 * target by itself; only an administrator can select one.
 */
class TelegramChatService
{
    public const string OK = 'ok';

    public const QUERY_RULES = ['required', 'string', 'max:100'];

    public const string CHAT_NOT_FOUND = 'chat_not_found';

    public const string UNSUPPORTED_TYPE = 'unsupported_type';

    public const string BOT_NOT_MEMBER = 'bot_not_member';

    public const string NOT_ADMIN = 'not_admin';

    public const string CHANNEL_CANNOT_POST = 'channel_cannot_post';

    public const string NO_BOT = 'no_bot';

    public const string CHECK_UNAVAILABLE = 'check_unavailable';

    public const string INVALID_INPUT = 'invalid_input';

    /**
     * Record a my_chat_member event only when it is newer than the latest
     * explicit check or membership event.
     */
    public function discover(array $update, TelegramSetting $settings): ?TelegramChat
    {
        $membership = $update['my_chat_member'] ?? null;
        if (! is_array($membership)) {
            return null;
        }

        $chat = $membership['chat'] ?? null;
        $member = $membership['new_chat_member'] ?? null;
        $botId = $settings->bot_id;

        if (! $botId || ! is_array($chat) || ! is_array($member)) {
            return null;
        }

        if ((int) data_get($member, 'user.id', 0) !== $botId) {
            return null;
        }

        $chatId = $chat['id'] ?? null;
        $type = $chat['type'] ?? null;
        if (! is_int($chatId) || ! is_string($type) || ! $this->supportedType($type)) {
            return null;
        }

        $existing = TelegramChat::query()->where('chat_id', $chatId)->first();
        $eventDate = (int) ($membership['date'] ?? 0);

        if ($existing !== null && $eventDate > 0) {
            $lastKnownAt = max(
                $existing->last_checked_at?->timestamp ?? 0,
                $existing->last_event_at?->timestamp ?? 0,
            );
            if ($eventDate <= $lastKnownAt) {
                return $existing;
            }
        }

        $status = is_string($member['status'] ?? null) ? $member['status'] : TelegramChat::STATUS_UNKNOWN;
        if (! in_array($status, $this->statuses(), true)) {
            $status = TelegramChat::STATUS_UNKNOWN;
        }

        $attributes = [
            'type' => $type,
            'title' => is_string($chat['title'] ?? null) ? $chat['title'] : $existing?->title,
            'username' => is_string($chat['username'] ?? null) ? $chat['username'] : $existing?->username,
            'bot_status' => $status,
            'can_post_messages' => (bool) ($member['can_post_messages'] ?? false),
            'source' => $existing?->source ?? 'discovered',
            'last_event_at' => $eventDate > 0 ? Carbon::createFromTimestamp($eventDate) : now(),
            'last_error_code' => null,
        ];

        $model = TelegramChat::query()->updateOrCreate(['chat_id' => $chatId], $attributes);

        if ($model->isSelected($settings) && ! $model->isUsable()) {
            $this->deactivate($settings, $model, 'target_unavailable');
        }

        return $model;
    }

    /**
     * A group that upgrades to a supergroup keeps its old queued tasks; the
     * old candidate is marked as migrated and never auto-retargeted by title.
     */
    public function recordMigration(array $message, TelegramSetting $settings): void
    {
        $from = $message['chat']['id'] ?? null;
        $to = $message['migrate_to_chat_id'] ?? null;

        if (! is_int($from) || ! is_int($to) || $from === 0 || $to === 0 || $from === $to) {
            return;
        }

        $chat = TelegramChat::query()->where('chat_id', $from)->first();
        if ($chat === null) {
            return;
        }

        $chat->forceFill(['migrated_to_chat_id' => $to])->save();

        if ($chat->isSelected($settings)) {
            $this->deactivate($settings, $chat, 'target_migrated');
        }
    }

    /**
     * Re-read a chat and the Bot membership from Telegram.
     *
     * @return array{code: string, chat: TelegramChat|null, message: string}
     */
    public function refresh(TelegramChat $chat, TelegramSetting $settings): array
    {
        $result = $this->verify($chat->chat_id, $settings);

        if ($result['chat'] !== null
            && $result['chat']->isSelected($settings)
            && ! $result['chat']->isUsable()) {
            $this->deactivate($settings, $result['chat'], 'target_unavailable');
        }

        return $result;
    }

    /**
     * Add a target by numeric ID or public @username. This only creates a
     * candidate; the administrator must still select it explicitly.
     *
     * @return array{code: string, chat: TelegramChat|null, message: string}
     */
    public function addManual(string $query, TelegramSetting $settings): array
    {
        $query = trim($query);

        if ($query === ''
            || (preg_match('/^-?\d+$/', $query) !== 1
                && preg_match('/^@?[A-Za-z][A-Za-z0-9_]{4,}$/', $query) !== 1)) {
            return $this->result(self::INVALID_INPUT, null, '请输入数字 chat ID 或公开的 @username。');
        }

        $result = $this->verify($query, $settings);

        if ($result['code'] === self::OK && $result['chat'] !== null) {
            $result['message'] = '已核验并加入候选，尚未启用。';
        }

        return $result;
    }

    /**
     * Select a verified target. Selection bumps the settings version and
     * cancels queued announcements so no old task is ever sent to a new chat.
     *
     * @return array{code: string, chat: TelegramChat|null, message: string}
     */
    public function select(TelegramChat $chat, TelegramSetting $settings, User $actor): array
    {
        $result = $this->refresh($chat, $settings);
        if ($result['code'] !== self::OK || $result['chat'] === null) {
            return $result;
        }

        $chat = $result['chat']->refresh();

        if ($chat->isSelected($settings)) {
            $this->writeSnapshot($settings, $chat);

            return $this->result(self::OK, $chat, '该群组/频道已经是当前公告目标。');
        }

        $before = $this->publicValues($settings);

        DB::transaction(function () use ($chat, $settings, $actor, $before): void {
            $locked = TelegramSetting::query()->lockForUpdate()->findOrFail(1);
            $this->writeSnapshot($locked, $chat);
            $locked->version++;
            $locked->save();

            $this->cancelAnnouncements('target_changed');
            $this->recordOperation($locked, $actor, 'target_selected', $before);
        });

        return $this->result(self::OK, $chat, '已选择公告目标，排队中的旧公告已取消。');
    }

    /**
     * Remove the selected target. Candidate rows are kept for later reuse.
     */
    public function clear(TelegramSetting $settings, User $actor): array
    {
        if ($settings->announcement_chat_id === null) {
            return $this->result(self::OK, null, '当前没有已选择的公告目标。');
        }

        $before = $this->publicValues($settings);

        DB::transaction(function () use ($settings, $actor, $before): void {
            $locked = TelegramSetting::query()->lockForUpdate()->findOrFail(1);
            $locked->announcement_chat_id = null;
            $locked->announcement_chat_title = null;
            $locked->announcement_chat_type = null;
            $locked->version++;
            $locked->save();

            $this->cancelAnnouncements('target_cleared');
            $this->recordOperation($locked, $actor, 'target_cleared', $before);
        });

        return $this->result(self::OK, null, '已取消公告目标，排队中的公告已取消。');
    }

    /**
     * Called after Telegram rejects a send permanently. The target is cleared
     * and queued announcements are cancelled; the candidate row is preserved.
     */
    public function disableSelected(TelegramChat $chat, string $code): void
    {
        $settings = TelegramSetting::current();

        if ($chat->isSelected($settings)) {
            $this->deactivate($settings, $chat, $code);
        }
    }

    /**
     * Existing installs only stored the environment target snapshot. Show it
     * as an unverified candidate without making an external request on load.
     */
    public function syncSelected(TelegramSetting $settings): void
    {
        if ($settings->announcement_chat_id === null) {
            return;
        }

        $exists = TelegramChat::query()->where('chat_id', $settings->announcement_chat_id)->exists();
        if ($exists) {
            return;
        }

        TelegramChat::query()->create([
            'chat_id' => $settings->announcement_chat_id,
            'type' => $settings->announcement_chat_type ?: TelegramChat::TYPE_UNKNOWN,
            'title' => $settings->announcement_chat_title,
            'bot_status' => TelegramChat::STATUS_UNKNOWN,
            'can_post_messages' => false,
            'source' => 'environment',
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, TelegramChat>
     */
    public function candidates(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->candidateQuery()->get();
    }

    public function candidateQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return TelegramChat::query()->orderByDesc('last_checked_at')->orderByDesc('id');
    }

    /**
     * @return array{code: string, chat: TelegramChat|null, message: string}
     */
    private function verify(string|int $query, TelegramSetting $settings): array
    {
        if (! $settings->hasToken() || ! $settings->bot_id) {
            return $this->result(self::NO_BOT, null, '请先导入并核验 Bot，再核验公告目标。');
        }

        $api = new TelegramApi($settings->token);
        $chatResult = $api->getChat($query);
        if (! $chatResult->ok) {
            return $this->result(self::CHAT_NOT_FOUND, null, 'Telegram 未返回该聊天，请确认 Bot 已加入且 ID 或用户名正确。');
        }

        $chatId = $chatResult->result['id'] ?? null;
        $type = $chatResult->result['type'] ?? null;
        if (! is_int($chatId) || ! is_string($type) || ! $this->supportedType($type)) {
            return $this->result(self::UNSUPPORTED_TYPE, null, '只支持普通群、超级群和频道，不支持私聊或其他聊天类型。');
        }

        $memberResult = $api->getChatMember($chatId, $settings->bot_id);
        if (! $memberResult->ok && ! in_array($memberResult->errorCode, [400, 403], true)) {
            return $this->result(self::CHECK_UNAVAILABLE, null, 'Telegram 暂时无法确认 Bot 权限，请稍后重试；当前目标和待发公告保持不变。');
        }

        $status = $memberResult->ok
            ? (is_string($memberResult->result['status'] ?? null) ? $memberResult->result['status'] : TelegramChat::STATUS_UNKNOWN)
            : TelegramChat::STATUS_LEFT;
        if (! in_array($status, $this->statuses(), true)) {
            $status = TelegramChat::STATUS_UNKNOWN;
        }

        $canPost = $memberResult->ok && (bool) ($memberResult->result['can_post_messages'] ?? false);

        $code = match (true) {
            ! $memberResult->ok => self::BOT_NOT_MEMBER,
            ! in_array($status, [TelegramChat::STATUS_CREATOR, TelegramChat::STATUS_ADMINISTRATOR], true) => self::NOT_ADMIN,
            $type === TelegramChat::TYPE_CHANNEL && ! $canPost => self::CHANNEL_CANNOT_POST,
            default => self::OK,
        };

        $existing = TelegramChat::query()->where('chat_id', $chatId)->first();

        $chat = TelegramChat::query()->updateOrCreate(['chat_id' => $chatId], [
            'type' => $type,
            'title' => is_string($chatResult->result['title'] ?? null) ? $chatResult->result['title'] : null,
            'username' => is_string($chatResult->result['username'] ?? null) ? $chatResult->result['username'] : null,
            'bot_status' => $status,
            'can_post_messages' => $canPost,
            'source' => $existing?->source ?? 'manual',
            'last_checked_at' => now(),
            'last_error_code' => $code === self::OK ? null : $code,
        ]);

        return $this->result($code, $chat, $this->message($code, $chat));
    }

    /**
     * @return list<string>
     */
    private function statuses(): array
    {
        return [
            TelegramChat::STATUS_CREATOR,
            TelegramChat::STATUS_ADMINISTRATOR,
            TelegramChat::STATUS_MEMBER,
            TelegramChat::STATUS_RESTRICTED,
            TelegramChat::STATUS_LEFT,
            TelegramChat::STATUS_KICKED,
            TelegramChat::STATUS_UNKNOWN,
        ];
    }

    private function supportedType(string $type): bool
    {
        return in_array($type, [
            TelegramChat::TYPE_GROUP,
            TelegramChat::TYPE_SUPERGROUP,
            TelegramChat::TYPE_CHANNEL,
        ], true);
    }

    private function deactivate(TelegramSetting $settings, TelegramChat $chat, string $code): void
    {
        DB::transaction(function () use ($settings, $chat, $code): void {
            $locked = TelegramSetting::query()->lockForUpdate()->findOrFail(1);

            if ($locked->announcement_chat_id !== $chat->chat_id) {
                return;
            }

            $locked->announcement_chat_id = null;
            $locked->announcement_chat_title = null;
            $locked->announcement_chat_type = null;
            $locked->version++;
            $locked->save();

            $this->cancelAnnouncements($code);
        });

        $chat->forceFill(['last_error_code' => $code])->save();
    }

    private function writeSnapshot(TelegramSetting $settings, TelegramChat $chat): void
    {
        $settings->announcement_chat_id = $chat->chat_id;
        $settings->announcement_chat_title = $chat->title;
        $settings->announcement_chat_type = $chat->type;
        $settings->save();
    }

    private function cancelAnnouncements(string $code): void
    {
        TelegramDelivery::query()
            ->where('kind', TelegramDelivery::KIND_ANNOUNCEMENT)
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update([
                'status' => TelegramDelivery::STATUS_CANCELLED,
                'error_code' => $code,
                'updated_at' => now(),
            ]);
    }

    private function message(string $code, TelegramChat $chat): string
    {
        return match ($code) {
            self::OK => '核验通过：Bot 是管理员'.($chat->type === TelegramChat::TYPE_CHANNEL ? '且可发布消息' : '').'。',
            self::BOT_NOT_MEMBER => 'Bot 尚未加入该聊天，或已被移除。请先添加并设为管理员。',
            self::NOT_ADMIN => 'Bot 已加入，但不是管理员，无法作为公告目标。',
            self::CHANNEL_CANNOT_POST => 'Bot 是频道管理员，但没有「发布消息」权限。',
            default => '无法核验该目标。',
        };
    }

    /**
     * @return array{code: string, chat: TelegramChat|null, message: string}
     */
    private function result(string $code, ?TelegramChat $chat, string $message): array
    {
        return ['code' => $code, 'chat' => $chat, 'message' => $message];
    }

    /**
     * @return array<string, mixed>
     */
    private function publicValues(TelegramSetting $settings): array
    {
        return $settings->only([
            'announcement_chat_id', 'announcement_chat_title', 'announcement_chat_type', 'version',
        ]);
    }

    private function recordOperation(TelegramSetting $settings, User $actor, string $action, array $before): void
    {
        TelegramSettingOperation::create([
            'setting_id' => $settings->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->publicValues($settings),
            'created_at' => now(),
        ]);
    }
}
