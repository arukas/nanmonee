<?php

namespace App\Mcp;

use App\Http\Requests\UpdateTelegramStatusRequest;
use App\Http\Requests\UpdateTelegramTokenRequest;
use App\Models\AdminMcpToken;
use App\Models\SiteResetSetting;
use App\Models\TelegramBinding;
use App\Models\TelegramBindingTicket;
use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Services\Telegram\TelegramActionResult;
use App\Services\Telegram\TelegramBindingService;
use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramChatService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

class TelegramTools
{
    private const DELIVERY_STATUSES = [
        TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING, TelegramDelivery::STATUS_SENT,
        TelegramDelivery::STATUS_FAILED, TelegramDelivery::STATUS_UNKNOWN, TelegramDelivery::STATUS_CANCELLED,
    ];

    public function __construct(
        private TelegramBot $bot,
        private TelegramChatService $chats,
        private TelegramBindingService $bindings,
    ) {
    }

    public function tools(): array
    {
        $manage = [AdminMcpToken::MANAGE];
        $chat = fn (JsonSchema $schema): array => ['candidate_id' => $schema->integer()->min(1)->required()];
        $ticket = fn (JsonSchema $schema): array => ['ticket_id' => $schema->integer()->min(1)->required()];

        return [
            new AdminTool('telegram_settings_get', '查看 Telegram 站点配置、服务开关及待发数量。', $this->settings(...)),
            new AdminTool(
                'telegram_deliveries_list',
                '分页查看 Telegram 安全投递摘要。',
                $this->deliveries(...),
                fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1), 'status' => $schema->string()->enum(self::DELIVERY_STATUSES)]
            ),
            new AdminTool(
                'telegram_chats_list',
                '分页查询已保存的 Telegram 公告候选群与频道。',
                $this->candidates(...),
                fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1)]
            ),
            $this->settingTool('telegram_import', '主动核验并导入环境变量中的 Bot。', fn (Request $request): array =>
                $this->result($this->bot->importFromEnvironment($request->user())), external: true),
            $this->settingTool(
                'telegram_token_replace',
                '核验并替换站点 Bot Token。',
                $this->replaceToken(...),
                fn (JsonSchema $schema): array => ['token' => $schema->string()->max(255)->required()],
                external: true
            ),
            $this->settingTool(
                'telegram_status_set',
                '启用或停用站点 Bot。',
                $this->setStatus(...),
                fn (JsonSchema $schema): array => ['enabled' => $schema->boolean()->required()]
            ),
            $this->settingTool(
                'telegram_schedule_set',
                '修改日报时间，使用站点业务时区。',
                $this->schedule(...),
                fn (JsonSchema $schema): array => ['daily_report_time' => $schema->string()->required()->description('24 小时制 HH:MM')]
            ),
            $this->settingTool('telegram_webhook_register', '将 Telegram Webhook 注册到当前面板地址。', fn (Request $request): array =>
                $this->result($this->bot->registerWebhook($request->user())), external: true),
            $this->settingTool('telegram_webhook_delete', '删除当前 Bot 的 Telegram Webhook。', fn (Request $request): array =>
                $this->result($this->bot->deleteWebhook($request->user())), external: true),
            $this->settingTool('telegram_diagnostics', '向 Telegram 核验 Bot 和 Webhook，返回安全诊断摘要。', $this->diagnostics(...), external: true),
            $this->settingTool(
                'telegram_chat_add',
                '核验数字 chat ID 或公开用户名，加入公告候选。',
                $this->addChat(...),
                fn (JsonSchema $schema): array => ['query' => $schema->string()->max(100)->required()],
                external: true
            ),
            new AdminTool(
                'telegram_chat_refresh',
                '向 Telegram 核验指定候选群或频道。',
                fn (Request $request, TelegramChat $chat): array =>
                $this->chatResult($this->chats->refresh($chat, TelegramSetting::current())),
                $chat,
                $manage,
                'candidate_id',
                $this->chatTarget(...),
                external: true
            ),
            new AdminTool(
                'telegram_chat_select',
                '重新核验并选择一个公告目标。',
                fn (Request $request, TelegramChat $chat): array =>
                $this->chatResult($this->chats->select($chat, TelegramSetting::current(), $request->user())),
                $chat,
                $manage,
                'candidate_id',
                $this->chatTarget(...),
                external: true
            ),
            $this->settingTool('telegram_target_clear', '清空公告目标并取消相应的待发公告。', fn (Request $request): array =>
                $this->chatResult($this->chats->clear(TelegramSetting::current(), $request->user()))),
            new AdminTool('telegram_binding_get', '查看本人 Telegram 绑定、通知偏好及待确认票据。', $this->binding(...)),
            new AdminTool(
                'telegram_ticket_issue',
                '生成本人 Telegram 绑定票据。用同一 Token 领取私聊命令。',
                $this->issueTicket(...),
                scopes: [AdminMcpToken::MANAGE, AdminMcpToken::SENSITIVE],
                throttle: 'telegram-ticket'
            ),
            new AdminTool('telegram_ticket_get', '按 ID 查询本人绑定票据是否已获得私聊授权。', fn (Request $request, TelegramBindingTicket $ticket): array =>
                $this->ticket($ticket), $ticket, targetArgument: 'ticket_id', authorize: $this->ticketTarget(...)),
            new AdminTool('telegram_ticket_cancel', '取消本人尚未完成的绑定票据。', fn (Request $request): array =>
                ['cancelled' => $this->bindings->cancelOpenTickets($request->user())], scopes: $manage),
            new AdminTool(
                'telegram_binding_confirm',
                '在收到 Telegram 私聊授权后确认本人绑定。',
                $this->confirm(...),
                $ticket,
                $manage,
                'ticket_id',
                $this->ticketTarget(...)
            ),
            new AdminTool(
                'telegram_binding_preferences_set',
                '修改本人日报和公告私聊偏好。',
                $this->preferences(...),
                fn (JsonSchema $schema): array => ['daily' => $schema->boolean(), 'announcement' => $schema->boolean()],
                $manage
            ),
            new AdminTool('telegram_binding_unbind', '解绑本人 Telegram 并取消相应待发提醒。', fn (Request $request): array =>
                ['unbound' => $this->bindings->unbind($request->user())], scopes: $manage),
        ];
    }

    private function settingTool(string $name, string $description, \Closure $action, ?\Closure $input = null, bool $external = false): AdminTool
    {
        return new AdminTool(
            $name,
            $description,
            $action,
            $input,
            [AdminMcpToken::MANAGE],
            authorize: fn () => Gate::authorize('update', TelegramSetting::class),
            external: $external
        );
    }

    private function settings(): array
    {
        Gate::authorize('view', TelegramSetting::class);
        $settings = TelegramSetting::findOrFail(1);

        return [
            ...$settings->only(['bot_username', 'bot_name', 'is_enabled', 'daily_report_time', 'version']),
            'environment_enabled' => (bool) config('telegram.enabled'),
            'environment_has_token' => config('telegram.bot_token') !== null,
            'has_token' => $settings->hasToken(),
            'has_webhook' => $settings->webhook_url !== null,
            'business_timezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'selected_chat_id' => $settings->announcement_chat_id === null ? null : (string) $settings->announcement_chat_id,
            'pending_deliveries' => TelegramDelivery::query()->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])->count(),
        ];
    }

    private function deliveries(Request $request): array
    {
        Gate::authorize('view', TelegramSetting::class);
        $filter = $request->validate(['status' => ['sometimes', Rule::in(self::DELIVERY_STATUSES)]]);
        $page = TelegramDelivery::query()->when($filter['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->simplePaginate(15, ['id', 'kind', 'status', 'attempts', 'error_code', 'telegram_message_id', 'created_at'], 'page', $this->page($request));

        return $this->collection($page, fn (TelegramDelivery $delivery): array => [
            ...$delivery->only(['id', 'kind', 'status', 'attempts', 'error_code', 'telegram_message_id']),
            'created_at' => $delivery->created_at->toIso8601String(),
        ]);
    }

    private function candidates(Request $request): array
    {
        Gate::authorize('view', TelegramSetting::class);

        return $this->collection($this->chats->candidateQuery()->simplePaginate(15, ['*'], 'page', $this->page($request)), $this->chat(...));
    }

    private function page(Request $request): int
    {
        return $request->validate(['page' => ['sometimes', 'integer:strict', 'min:1', 'max:100000']])['page'] ?? 1;
    }

    private function collection(Paginator $page, callable $serialize): array
    {
        return ['rows' => $page->map($serialize)->all(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null];
    }

    private function replaceToken(Request $request): array
    {
        $data = FormRequestValidator::validate(UpdateTelegramTokenRequest::class, $request->all());

        return $this->result($this->bot->replaceToken($request->user(), $data['token']));
    }

    private function setStatus(Request $request): array
    {
        $data = FormRequestValidator::validate(UpdateTelegramStatusRequest::class, $request->all());

        return $this->result($this->bot->setEnabled($request->user(), (bool) $data['enabled']));
    }

    private function schedule(Request $request): array
    {
        $data = $request->validate(['daily_report_time' => TelegramBot::DAILY_REPORT_RULES]);

        return $this->result($this->bot->setDailyReportTime($request->user(), $data['daily_report_time']));
    }

    private function diagnostics(Request $request): array
    {
        $result = $this->bot->runDiagnostics($request->user());
        $this->result($result);
        $settings = TelegramSetting::findOrFail(1);

        return [
            ...Arr::only($result->data, ['bot_ok', 'bot_username', 'bot_id', 'webhook_ok', 'pending_updates', 'has_webhook_error', 'has_custom_certificate']),
            'webhook_matches' => ($result->data['webhook_url'] ?? null) === $settings->webhookUrl(),
        ];
    }

    private function result(TelegramActionResult $result): array
    {
        if (! $result->ok) {
            throw new AdminMcpOperationException($result->data['code'] ?? 'not_ready', Arr::only($result->data, ['retry_after_seconds']));
        }

        return ['applied' => true];
    }

    private function addChat(Request $request): array
    {
        $data = $request->validate(['query' => TelegramChatService::QUERY_RULES]);

        return $this->chatResult($this->chats->addManual($data['query'], TelegramSetting::current()));
    }

    private function chatTarget(Request $request): TelegramChat
    {
        Gate::authorize('update', TelegramSetting::class);
        $data = $request->validate(['candidate_id' => ['required', 'integer:strict', 'min:1']]);

        return TelegramChat::findOrFail($data['candidate_id']);
    }

    private function chat(TelegramChat $chat): array
    {
        return [
            ...$chat->only(['id', 'title', 'username', 'type', 'bot_status', 'can_post_messages', 'last_error_code']),
            'chat_id' => (string) $chat->chat_id,
            'last_checked_at' => $chat->last_checked_at?->toIso8601String(),
        ];
    }

    private function chatResult(array $result): array
    {
        if ($result['code'] !== TelegramChatService::OK) {
            throw new AdminMcpOperationException($result['code']);
        }

        return ['candidate_id' => $result['chat']?->id];
    }

    private function binding(Request $request): array
    {
        $settings = TelegramSetting::findOrFail(1);
        $binding = $this->bindings->bindingForUser($request->user());
        $ticket = TelegramBindingTicket::query()->where('user_id', $request->user()->id)
            ->whereNull('used_at')->where('expires_at', '>', now())->latest('id')->first();

        return [
            'bot_ready' => $this->bindings->isReady($settings),
            'bot_username' => $settings->bot_username,
            'binding' => $binding === null ? null : $this->bindingSummary($binding),
            'ticket' => $ticket === null ? null : $this->ticket($ticket),
        ];
    }

    private function bindingSummary(TelegramBinding $binding): array
    {
        return [
            ...$binding->only(['daily_enabled', 'announcement_enabled', 'version']),
            'telegram_id_hint' => $binding->maskedTelegramId(),
        ];
    }

    private function issueTicket(Request $request, mixed $subject, string $callId): array
    {
        abort_unless(request()->isSecure(), 403);
        $settings = TelegramSetting::findOrFail(1);
        abort_unless($this->bindings->isReady($settings), 503);
        ['ticket' => $ticket, 'token' => $secret] = $this->bindings->createTicket($request->user());
        $attachment = app(AdminMcpAttachments::class)->issue(
            $callId,
            'telegram-start.txt',
            'text/plain',
            '/start '.$secret,
            $ticket,
            [AdminMcpToken::MANAGE],
        );

        return ['ticket_id' => $ticket->id, 'bot_username' => $settings->bot_username, 'expires_at' => $ticket->expires_at->toIso8601String(), 'attachment' => $attachment];
    }

    private function ticketTarget(Request $request): TelegramBindingTicket
    {
        $data = $request->validate(['ticket_id' => ['required', 'integer:strict', 'min:1']]);

        return TelegramBindingTicket::query()->where('user_id', $request->user()->id)->findOrFail($data['ticket_id']);
    }

    private function ticket(TelegramBindingTicket $ticket): array
    {
        return [
            'ticket_id' => $ticket->id,
            'expires_at' => $ticket->expires_at->toIso8601String(),
            'scanned' => $ticket->isScanned(),
            'used' => $ticket->used_at !== null,
            'expired' => $ticket->isExpired(),
            'telegram_id_hint' => $ticket->maskedTelegramId(),
        ];
    }

    private function confirm(Request $request, TelegramBindingTicket $ticket): array
    {
        $result = $this->bindings->confirm($request->user(), $ticket->id);
        if ($result['code'] !== TelegramBindingService::CONFIRM_BOUND) {
            throw new AdminMcpOperationException($result['code']);
        }

        return ['ticket_id' => $ticket->id, 'binding' => $this->bindingSummary($result['binding'])];
    }

    private function preferences(Request $request): array
    {
        $data = $request->validate(TelegramBindingService::PREFERENCE_RULES);
        $binding = $this->bindings->updatePreferences($request->user(), (bool) ($data['daily'] ?? false), (bool) ($data['announcement'] ?? false));
        abort_if($binding === null, 404);

        return $this->bindingSummary($binding);
    }
}
