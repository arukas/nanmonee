<?php

namespace App\Services\Telegram;

use App\Models\TelegramSetting;

class TelegramWebhookHandler
{
    public function __construct(
        private readonly TelegramDeliveryService $deliveries,
        private readonly TelegramBindingService $bindings,
        private readonly TelegramChatService $chats,
        private readonly TelegramUsageService $usage,
    ) {
    }

    public function handle(array $update, TelegramSetting $settings): string
    {
        $updateId = (int) ($update['update_id'] ?? 0);

        if (is_array($update['message'] ?? null)) {
            $this->chats->recordMigration($update['message'], $settings);
            $this->handleMessage($update['message'], $settings, $updateId);

            return 'message';
        }

        if (is_array($update['my_chat_member'] ?? null)) {
            $this->chats->discover($update, $settings);

            return 'my_chat_member';
        }

        return 'other';
    }

    private function handleMessage(array $message, TelegramSetting $settings, int $updateId): void
    {
        $chat = $message['chat'] ?? null;
        $from = $message['from'] ?? null;

        if (! is_array($chat) || ! is_array($from) || $updateId <= 0) {
            return;
        }

        // Commands are only accepted in a private chat with a real member.
        if (($chat['type'] ?? null) !== 'private' || ($from['is_bot'] ?? true) !== false) {
            return;
        }

        $chatId = $chat['id'] ?? null;
        $telegramUserId = $from['id'] ?? null;
        if (! is_int($chatId) || ! is_int($telegramUserId)) {
            return;
        }

        [$command, $argument] = $this->parseCommand(is_string($message['text'] ?? null) ? $message['text'] : null);
        if ($command === null) {
            return;
        }

        $text = match ($command) {
            'help' => $this->helpText($settings),
            'start' => $this->startText($argument, $telegramUserId, $chatId),
            'stop' => $this->stopText($chatId),
            'usage' => $this->usageText($chatId),
            default => "未知命令。\n\n".$this->helpText($settings),
        };

        $this->deliveries->queueReply($updateId, $chatId, $text);
    }

    private function startText(string $argument, int $telegramUserId, int $chatId): string
    {
        $site = url('/telegram');

        if ($argument !== '') {
            $result = $this->bindings->scan($argument, $telegramUserId, $chatId);
            $masked = $result['ticket']?->maskedTelegramId() ?? '';

            return match ($result['code']) {
                TelegramBindingService::SCAN_SCANNED => '绑定票据已记录（Telegram '.$masked."）。\n请回到网站「Telegram 通知」页面点击「确认绑定」：".$site,
                TelegramBindingService::SCAN_ALREADY_BOUND => '该 Telegram 已绑定你的账号，无需重复操作：'.$site,
                TelegramBindingService::SCAN_CHAT_TAKEN => '该 Telegram 已绑定其他账号。请先在原账号网页解绑后再试。',
                TelegramBindingService::SCAN_EXPIRED => '票据已过期，请回网站重新生成：'.$site,
                default => '票据无效或已被使用，请回网站重新生成：'.$site,
            };
        }

        $binding = $this->bindings->bindingForChat($chatId);
        if ($binding !== null) {
            return '你的 Telegram 已绑定 nanmonee 账号（'.$binding->maskedTelegramId()."）。\n可在网站调整日报/公告偏好：".$site;
        }

        return "当前 Telegram 尚未绑定账号。\n请先登录网站生成绑定票据：".$site."\n然后私聊我发送 /start <票据>。";
    }

    private function stopText(int $chatId): string
    {
        $binding = $this->bindings->bindingForChat($chatId);
        if ($binding === null) {
            return '当前 Telegram 未绑定账号，无需停止推送。';
        }

        $this->bindings->unsubscribeAll($binding);

        return '已停止全部私人推送（日报与公告）。可在网站重新开启：'.url('/telegram');
    }

    private function usageText(int $chatId): string
    {
        $binding = $this->bindings->bindingForChat($chatId);
        if ($binding === null) {
            return '当前 Telegram 尚未绑定账号，无法查询用量。请先登录网站绑定：'.url('/telegram');
        }

        if (! $binding->user->is_active) {
            return '账号已停用，无法查询用量。请联系管理员。';
        }

        return $this->usage->usageText($binding->user);
    }

    private function parseCommand(?string $text): array
    {
        if ($text === null || ! str_starts_with(ltrim($text), '/')) {
            return [null, ''];
        }

        $parts = preg_split('/\s+/', trim($text), 2) ?: [];
        $raw = substr($parts[0], 1);
        $command = strtolower(explode('@', $raw, 2)[0]);

        return [$command, trim($parts[1] ?? '')];
    }

    private function helpText(TelegramSetting $settings): string
    {
        $name = $settings->bot_username ? '@'.$settings->bot_username : 'nanmonee Bot';

        return implode("\n", [
            $name.' 使用说明',
            '',
            '/help 查看本说明',
            '/start 绑定 Telegram 通知',
            '/start <票据> 完成网站生成的绑定票据',
            '/stop 停止全部私人推送',
            '/usage 查询今日与当前周期用量',
            '',
            '绑定与推送偏好请登录网站后设置：'.url('/telegram'),
        ]);
    }
}
