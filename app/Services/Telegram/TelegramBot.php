<?php

namespace App\Services\Telegram;

use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\TelegramSettingOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TelegramBot
{
    public const DAILY_REPORT_RULES = ['required', 'date_format:H:i'];

    public function importFromEnvironment(User $actor): TelegramActionResult
    {
        $token = config('telegram.bot_token');
        if (! is_string($token) || trim($token) === '') {
            return TelegramActionResult::fail('环境中没有可导入的 TELEGRAM_BOT_TOKEN，请先配置或直接粘贴 Token。');
        }

        return $this->verifyAndStore($actor, trim($token), 'imported');
    }

    public function replaceToken(User $actor, string $token): TelegramActionResult
    {
        $token = trim($token);
        if ($token === '') {
            return TelegramActionResult::fail('Token 不能为空。');
        }

        return $this->verifyAndStore($actor, $token, 'token_replaced');
    }

    public function setEnabled(User $actor, bool $enabled): TelegramActionResult
    {
        $settings = TelegramSetting::current();

        if ($enabled && (! $settings->hasToken() || ! $settings->isVerified())) {
            return TelegramActionResult::fail('请先导入并核验 Bot，再启用站点 Bot。');
        }

        if ($settings->is_enabled === $enabled) {
            return TelegramActionResult::ok($enabled ? '站点 Bot 已处于启用状态。' : '站点 Bot 已处于停用状态。');
        }

        $before = $this->publicValues($settings);
        DB::transaction(function () use ($settings, $actor, $enabled, $before): void {
            $settings->is_enabled = $enabled;
            $settings->version++;
            $settings->save();

            if (! $enabled) {
                $this->cancelPending('site_disabled');
            }

            $this->recordOperation($settings, $actor, $enabled ? 'enabled' : 'disabled', $before);
        });

        return TelegramActionResult::ok($enabled ? '站点 Bot 已启用。' : '站点 Bot 已停用，排队中的消息已取消。');
    }

    public function setDailyReportTime(User $actor, string $time): TelegramActionResult
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return TelegramActionResult::fail('日报时间须为 24 小时制 HH:MM。');
        }

        $settings = TelegramSetting::current();
        if ($settings->daily_report_time === $time) {
            return TelegramActionResult::ok('日报时间未变化。');
        }

        $before = $this->publicValues($settings);
        DB::transaction(function () use ($settings, $actor, $time, $before): void {
            $settings->daily_report_time = $time;
            $settings->save();
            $this->recordOperation($settings, $actor, 'daily_report_time', $before);
        });

        return TelegramActionResult::ok('日报时间已更新为 '.$time.'。');
    }

    public function registerWebhook(User $actor): TelegramActionResult
    {
        $settings = TelegramSetting::current();
        if (! $settings->hasToken() || ! $settings->isVerified()) {
            return TelegramActionResult::fail('请先导入并核验 Bot，再注册 Webhook。');
        }

        $url = $settings->webhookUrl();
        if (! app()->environment(['local', 'testing']) && ! str_starts_with($url, 'https://')) {
            return TelegramActionResult::fail('Webhook 需要公网 HTTPS 地址，请检查 APP_URL。');
        }

        $secret = $settings->webhook_secret ?: Str::random(48);
        $result = (new TelegramApi($settings->token))->setWebhook($url, $secret);

        if (! $result->ok) {
            $settings->forceFill(['last_error_code' => $result->failure])->save();

            return TelegramActionResult::fail('Webhook 注册失败，Telegram 未接受当前地址。请检查 APP_URL 与网络。', $this->remoteFailure($result));
        }

        $before = $this->publicValues($settings);
        DB::transaction(function () use ($settings, $actor, $url, $secret, $before): void {
            $settings->webhook_url = $url;
            $settings->webhook_secret = $secret;
            $settings->last_error_code = null;
            $settings->save();
            $this->recordOperation($settings, $actor, 'webhook_registered', $before);
        });

        return TelegramActionResult::ok('Webhook 已注册到当前站点地址。');
    }

    public function deleteWebhook(User $actor): TelegramActionResult
    {
        $settings = TelegramSetting::current();
        if (! $settings->hasToken()) {
            return TelegramActionResult::fail('尚未配置 Bot Token。');
        }

        $result = (new TelegramApi($settings->token))->deleteWebhook();
        if (! $result->ok) {
            return TelegramActionResult::fail('Webhook 删除失败，请稍后再试。', $this->remoteFailure($result));
        }

        $before = $this->publicValues($settings);
        DB::transaction(function () use ($settings, $actor, $before): void {
            $settings->webhook_url = null;
            $settings->webhook_secret = null;
            $settings->save();
            $this->recordOperation($settings, $actor, 'webhook_deleted', $before);
        });

        return TelegramActionResult::ok('Webhook 已删除，Bot 不再接收站点更新。');
    }

    /**
     * Read-only diagnostics; never changes the registered webhook.
     */
    public function runDiagnostics(User $actor): TelegramActionResult
    {
        $settings = TelegramSetting::current();
        if (! $settings->hasToken()) {
            return TelegramActionResult::fail('尚未配置 Bot Token，无法诊断。');
        }

        $api = new TelegramApi($settings->token);
        $me = $api->getMe();
        $info = $api->getWebhookInfo();

        if (! $me->ok) {
            $settings->forceFill(['last_error_code' => $me->failure])->save();

            return TelegramActionResult::fail('Bot 身份核验失败，Token 可能已失效。');
        }

        $settings->forceFill([
            'bot_id' => (int) ($me->result['id'] ?? 0) ?: $settings->bot_id,
            'bot_username' => isset($me->result['username']) && is_string($me->result['username']) ? $me->result['username'] : $settings->bot_username,
            'bot_name' => isset($me->result['first_name']) && is_string($me->result['first_name']) ? $me->result['first_name'] : $settings->bot_name,
            'verified_at' => now(),
            'last_error_code' => null,
        ])->save();

        $webhook = $info->ok ? $info->result : [];

        return TelegramActionResult::ok('诊断完成。', [
            'bot_ok' => true,
            'bot_username' => $settings->bot_username,
            'bot_id' => $settings->bot_id,
            'webhook_ok' => $info->ok,
            'webhook_url' => is_string($webhook['url'] ?? null) ? $webhook['url'] : null,
            'pending_updates' => (int) ($webhook['pending_update_count'] ?? 0),
            'has_webhook_error' => isset($webhook['last_error_message']) || isset($webhook['last_error_date']),
            'has_custom_certificate' => (bool) ($webhook['has_custom_certificate'] ?? false),
        ]);
    }

    private function remoteFailure(TelegramResult $result): array
    {
        return match (true) {
            $result->isTransportFailure() => ['code' => 'unknown'],
            $result->isRateLimited() => ['code' => 'rate_limited', 'retry_after_seconds' => $result->retryAfter],
            default => ['code' => 'remote_rejected'],
        };
    }

    private function verifyAndStore(User $actor, string $token, string $action): TelegramActionResult
    {
        $api = new TelegramApi($token);
        $me = $api->getMe();
        if (! $me->ok) {
            return TelegramActionResult::fail('Bot 身份核验失败，请确认 Token 属于一个有效 Bot。', $this->remoteFailure($me));
        }

        $botId = (int) ($me->result['id'] ?? 0);
        if ($botId <= 0) {
            return TelegramActionResult::fail('Telegram 返回的 Bot 身份不完整，未保存配置。');
        }

        $settings = TelegramSetting::current();
        $differentBot = $settings->bot_id !== null && $settings->bot_id !== $botId;

        // Fetch the initial target before opening the transaction; it is an
        // external call and only used when the saved target is empty or stale.
        $group = null;
        $groupId = config('telegram.group_id');
        if (is_int($groupId) && $groupId !== 0 && ($differentBot || $settings->announcement_chat_id === null)) {
            $chat = $api->getChat($groupId);
            if ($chat->ok) {
                $group = $chat->result;
            }
        }

        DB::transaction(function () use ($actor, $token, $me, $action, $differentBot, $group, $groupId): void {
            $settings = TelegramSetting::query()->lockForUpdate()->findOrFail(1);
            $before = $this->publicValues($settings);

            $settings->token = $token;
            $settings->bot_id = (int) ($me->result['id'] ?? 0);
            $settings->bot_username = is_string($me->result['username'] ?? null) ? $me->result['username'] : null;
            $settings->bot_name = is_string($me->result['first_name'] ?? null) ? $me->result['first_name'] : null;
            $settings->verified_at = now();
            $settings->last_error_code = null;

            if ($differentBot) {
                $settings->version++;
                $settings->is_enabled = false;
                $settings->webhook_url = null;
                $settings->webhook_secret = null;
                $settings->announcement_chat_id = null;
                $settings->announcement_chat_title = null;
                $settings->announcement_chat_type = null;
            }

            if (! $differentBot && $settings->announcement_chat_id === null && is_int($groupId) && $groupId !== 0) {
                $settings->announcement_chat_id = $groupId;
                $settings->announcement_chat_title = is_string($group['title'] ?? null) ? $group['title'] : null;
                $settings->announcement_chat_type = is_string($group['type'] ?? null) ? $group['type'] : null;
            }

            $settings->save();

            if ($differentBot) {
                $this->resetForDifferentBot();
            }

            $this->recordOperation($settings, $actor, $action, $before);
        });

        if ($differentBot) {
            return TelegramActionResult::ok('已切换到另一个 Bot。旧绑定、旧公告目标与未发送消息已停用，请重新核验并启用。');
        }

        return TelegramActionResult::ok('Bot 身份已核验并保存。');
    }

    private function resetForDifferentBot(): void
    {
        TelegramDelivery::query()
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update(['status' => TelegramDelivery::STATUS_CANCELLED, 'error_code' => 'bot_changed', 'updated_at' => now()]);

        // Later Telegram features add these tables; guard keeps this service
        // usable while a migration rollout is in progress.
        foreach (['telegram_bindings', 'telegram_binding_tickets', 'telegram_chats'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    private function cancelPending(string $code): void
    {
        TelegramDelivery::query()
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update(['status' => TelegramDelivery::STATUS_CANCELLED, 'error_code' => $code, 'updated_at' => now()]);
    }

    private function publicValues(TelegramSetting $settings): array
    {
        return $settings->only([
            'bot_id', 'bot_username', 'bot_name', 'is_enabled', 'daily_report_time',
            'webhook_url', 'announcement_chat_id', 'announcement_chat_title',
            'announcement_chat_type', 'version', 'verified_at',
        ]);
    }

    private function recordOperation(TelegramSetting $settings, User $actor, string $action, ?array $before): void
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
