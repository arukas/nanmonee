<?php

namespace App\Services\Telegram;

use App\Models\TelegramBinding;
use App\Models\TelegramSetting;
use App\Models\User;

class TelegramWebhookHandler
{
    private const array MENU_BUTTONS = [
        '查用量' => 'usage',
        '管理订阅' => 'subscription',
        '通知设置' => 'notifications',
        '返回主菜单' => 'menu',
    ];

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

        $input = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        [$command, $argument] = $this->parseCommand($input);
        $preference = $command === null ? $this->preferenceButton($input) : null;
        $command ??= $preference === null ? (self::MENU_BUTTONS[$input] ?? null) : 'notifications';
        if ($command === null) {
            return;
        }

        $binding = $this->bindings->bindingForChat($chatId, $telegramUserId);
        if (in_array($command, ['usage', 'subscription', 'notifications', 'menu'], true)) {
            if ($preference !== null && $binding?->user?->is_active) {
                [$kind, $enabled] = $preference;
                $binding = $this->bindings->setPreference($binding, $kind, $enabled);
            }

            [$text, $markup] = $this->memberReply($command, $binding);
            $page = null;
            if ($command === 'subscription' && $binding?->user?->is_active && $binding->user->can('viewSubscription', User::class)) {
                $page = filter_var($argument === '' ? '1' : $argument, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
                if ($page === false) {
                    $page = null;
                    $text = '请输入有效页码，例如 /subscription 2。';
                }
            }
            $this->deliveries->queueReply($updateId, $chatId, $text, $markup, $binding?->user?->is_active ? $binding : null, $page);

            return;
        }

        $text = match ($command) {
            'help' => $this->helpText($settings),
            'start' => $this->startText($argument, $telegramUserId, $chatId, $binding),
            'stop' => $this->stopText($binding),
            default => "未知命令。\n\n".$this->helpText($settings),
        };

        $showMenu = $binding?->user?->is_active && ($command === 'help' || ($command === 'start' && $argument === ''));
        $this->deliveries->queueReply(
            $updateId,
            $chatId,
            $text,
            $showMenu ? $this->mainKeyboard($binding->user) : null,
            $showMenu ? $binding : null,
        );
    }

    private function startText(string $argument, int $telegramUserId, int $chatId, ?TelegramBinding $binding): string
    {
        $site = $this->panelUrl('telegram.show');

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

        if ($binding?->user?->is_active) {
            return '你的 Telegram 已绑定 nanmonee 账号（'.$binding->maskedTelegramId()."）。\n在下方菜单查看用量或设置通知。网页入口：".$site;
        }

        if ($binding !== null) {
            return '账号已停用，请联系管理员。';
        }

        return "当前 Telegram 尚未绑定账号。\n请先登录网站生成绑定票据：".$site."\n然后私聊我发送 /start <票据>。";
    }

    private function stopText(?TelegramBinding $binding): string
    {
        if ($binding === null) {
            return '当前 Telegram 未绑定账号，无需停止推送。';
        }

        $this->bindings->unsubscribeAll($binding);

        return '已停止全部私人推送。发送 /notifications 可重新开启。';
    }

    /** @return array{string, array|null} */
    private function memberReply(string $command, ?TelegramBinding $binding): array
    {
        if ($binding === null) {
            return ['当前 Telegram 尚未绑定账号。请先登录网站绑定：'.$this->panelUrl('telegram.show'), null];
        }

        if (! $binding->user?->is_active) {
            return ['账号已停用，无法操作。请联系管理员。', null];
        }

        return match ($command) {
            'usage' => [$this->usage->usageText($binding->user), $this->mainKeyboard($binding->user)],
            'subscription' => $this->subscriptionReply($binding->user),
            'notifications' => $this->notificationReply($binding),
            default => ['请选择下方功能。', $this->mainKeyboard($binding->user)],
        };
    }

    /** @return array{string, array|null} */
    private function subscriptionReply(User $user): array
    {
        if ($user->cannot('viewSubscription', User::class)) {
            return ['当前账号没有个人订阅。', $this->mainKeyboard($user)];
        }

        return [
            '登录面板后可复制订阅地址和查看客户端配置。',
            ['inline_keyboard' => [[['text' => '打开订阅管理', 'url' => $this->panelUrl('subscription.show')]]]],
        ];
    }

    /** @return array{string, array} */
    private function notificationReply(TelegramBinding $binding): array
    {
        $lines = ['通知设置'];
        $buttons = [];
        foreach (TelegramBinding::NOTIFICATION_PREFERENCES as $kind => ['label' => $label]) {
            $enabled = $binding->allows($kind);
            $lines[] = $label.'：'.($enabled ? '已开启' : '已关闭');
            $buttons[] = ($enabled ? '关闭' : '开启').$label;
        }

        return [implode("\n", $lines), $this->keyboard([...array_chunk($buttons, 2), ['返回主菜单']])];
    }

    /** @return array{string, bool}|null */
    private function preferenceButton(string $text): ?array
    {
        foreach (TelegramBinding::NOTIFICATION_PREFERENCES as $kind => ['label' => $label]) {
            if ($text === '开启'.$label) {
                return [$kind, true];
            }
            if ($text === '关闭'.$label) {
                return [$kind, false];
            }
        }

        return null;
    }

    private function mainKeyboard(User $user): array
    {
        return $this->keyboard([
            $user->can('viewSubscription', User::class) ? ['查用量', '管理订阅'] : ['查用量'],
            ['通知设置'],
        ]);
    }

    private function keyboard(array $rows): array
    {
        return [
            'keyboard' => array_map(fn (array $row): array => array_map(fn (string $text): array => ['text' => $text], $row), $rows),
            'resize_keyboard' => true,
        ];
    }

    private function panelUrl(string $route): string
    {
        return rtrim((string) config('app.url'), '/').route($route, absolute: false);
    }

    private function parseCommand(string $text): array
    {
        if (! str_starts_with($text, '/')) {
            return [null, ''];
        }

        $parts = preg_split('/\s+/', $text, 2) ?: [];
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
            '/start 查看主菜单或绑定指引',
            '/start <票据> 完成网站生成的绑定票据',
            '/stop 停止全部私人推送',
            '/usage 查询今日与当前周期用量',
            '/subscription 查询可用节点、三网线路与整机带宽',
            '/notifications 调整或恢复通知',
            '/menu 返回主菜单',
            '',
            '网页登录和绑定入口：'.$this->panelUrl('telegram.show'),
        ]);
    }
}
