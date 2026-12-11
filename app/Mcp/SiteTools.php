<?php

namespace App\Mcp;

use App\Enums\ResetMode;
use App\Http\Requests\OperationHistoryRequest;
use App\Http\Requests\SaveAnnouncementRequest;
use App\Http\Requests\UpdateAnnouncementPublicationRequest;
use App\Http\Requests\UpdateSiteResetSettingRequest;
use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use App\Models\Announcement;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Services\AnnouncementManagement;
use App\Services\OperationHistory;
use App\Services\SiteResetSettings;
use App\Services\Telegram\TelegramAnnouncementService;
use App\Subscriptions\SubscriptionFormat;
use App\Subscriptions\SubscriptionTemplates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

class SiteTools
{
    public function tools(): array
    {
        $write = [AdminMcpToken::MANAGE];
        $format = fn (JsonSchema $schema): array => [
            'format' => $schema->string()->enum(array_column(SubscriptionFormat::templateCases(), 'value'))->required(),
        ];
        $id = fn (JsonSchema $schema): array => ['announcement_id' => $schema->integer()->min(1)->required()];
        $announcement = AdminTool::model(Announcement::class, 'announcement_id', 'update');
        $page = fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1)];

        return [
            new AdminTool('site_reset_get', '查看站点默认重置规则、业务时区和可选规则。', $this->resetSettings(...)),
            new AdminTool(
                'site_reset_update',
                '更新默认重置规则与站点业务时区，重算相关分配日期。',
                $this->updateReset(...),
                fn (JsonSchema $schema): array => [
                    'default_reset_mode' => $schema->string()->enum($this->resetModes())->required(),
                    'business_timezone' => $schema->string()->required(),
                ],
                $write
            ),
            new AdminTool('subscription_templates_list', '列出支持的全局订阅模板格式。', fn (): array => [
                'formats' => array_map(fn (SubscriptionFormat $format): array => ['format' => $format->value, 'label' => $format->label()], SubscriptionFormat::templateCases()),
            ]),
            new AdminTool('subscription_template_get', '读取指定格式的全局订阅模板及覆盖状态。', $this->template(...), $format),
            new AdminTool(
                'subscription_template_save',
                '保存指定格式的全局模板。正文必须保留有效的节点占位符。',
                $this->saveTemplate(...),
                fn (JsonSchema $schema): array => [...$format($schema), 'body' => $schema->string()->max(65536)->required()],
                $write
            ),
            new AdminTool('subscription_template_reset', '将指定格式恢复为内置全局模板。', $this->resetTemplate(...), $format, $write),
            new AdminTool('announcements_list', '按页查询站内公告和草稿。', $this->announcements(...), $page),
            new AdminTool(
                'announcement_get',
                '查看公告正文、发布状态及 Telegram 推送可用性。',
                $this->announcement(...),
                $id,
                targetArgument: 'announcement_id',
                authorize: $announcement
            ),
            new AdminTool('announcement_create', '新建公告草稿。', $this->createAnnouncement(...), $this->announcementFields(...), $write),
            new AdminTool(
                'announcement_update',
                '修改现有公告的标题和正文。',
                $this->updateAnnouncement(...),
                fn (JsonSchema $schema): array => [...$id($schema), ...$this->announcementFields($schema)],
                $write,
                'announcement_id',
                $announcement
            ),
            new AdminTool(
                'announcement_publication_set',
                '发布或撤回公告。发布时可选择为成员或站点 Telegram 目标生成推送。',
                $this->publish(...),
                fn (JsonSchema $schema): array => [
                    ...$id($schema), 'is_published' => $schema->boolean()->required(),
                    'push_members' => $schema->boolean(), 'push_target' => $schema->boolean(),
                ],
                $write,
                'announcement_id',
                $announcement
            ),
            new AdminTool(
                'operations_list',
                '筛选后台业务操作及允许查看的变更摘要。',
                fn (Request $request): array => $this->history($request, false),
                fn (JsonSchema $schema): array => [
                    ...$this->historyFields($schema, array_keys(OperationHistory::SOURCES)),
                    'object_id' => $schema->integer()->min(1), 'action' => $schema->string()->enum(array_keys(OperationHistory::ACTIONS)),
                ]
            ),
            new AdminTool(
                'task_failures_list',
                '查询队列及定时任务的安全失败摘要。',
                fn (Request $request): array => $this->history($request, true),
                fn (JsonSchema $schema): array => $this->historyFields($schema, ['queue', 'schedule'])
            ),
            new AdminTool(
                'subscription_requests_list',
                '查看订阅请求的状态、平台格式和时间，可按成员筛选。',
                $this->subscriptionRequests(...),
                fn (JsonSchema $schema): array => [...$page($schema), 'member' => $schema->integer()->min(1)]
            ),
            new AdminTool(
                'mcp_calls_list',
                '分页查询本人 MCP 调用，可按签发 Token、入口或工具名筛选。',
                $this->calls(...),
                fn (JsonSchema $schema): array => [
                    ...$page($schema), 'token_id' => $schema->integer()->min(1),
                    'source' => $schema->string()->enum(['web', 'mcp']), 'tool' => $schema->string()->max(64),
                ]
            ),
        ];
    }

    private function resetModes(): array
    {
        return array_values(array_diff(array_column(ResetMode::cases(), 'value'), [ResetMode::SiteDefault->value]));
    }

    private function resetSettings(): array
    {
        Gate::authorize('update', SiteResetSetting::class);
        $setting = SiteResetSetting::findOrFail(1);

        return [
            'default_reset_mode' => $setting->default_reset_mode->value,
            'business_timezone' => $setting->business_timezone,
            'reset_modes' => $this->resetModes(),
            'business_timezones' => \DateTimeZone::listIdentifiers(),
        ];
    }

    private function updateReset(Request $request): array
    {
        Gate::authorize('update', SiteResetSetting::class);
        $data = FormRequestValidator::validate(UpdateSiteResetSettingRequest::class, $request->all());

        return ['operation_id' => app(SiteResetSettings::class)->update($request->user(), $data)];
    }

    private function format(Request $request): SubscriptionFormat
    {
        Gate::authorize('viewAny', User::class);
        abort_unless(request()->isSecure(), 403);
        $data = $request->validate(['format' => ['required', Rule::in(array_column(SubscriptionFormat::templateCases(), 'value'))]]);

        return SubscriptionFormat::from($data['format']);
    }

    private function template(Request $request): array
    {
        $format = $this->format($request);
        $override = app(SubscriptionTemplates::class)->override($format, null);

        return ['format' => $format->value, 'overridden' => $override !== null, 'body' => $override ?? $format->defaultTemplate()];
    }

    private function saveTemplate(Request $request): array
    {
        $format = $this->format($request);
        app(SubscriptionTemplates::class)->saveChecked($format, null, $request->get('body'));

        return ['format' => $format->value, 'overridden' => true];
    }

    private function resetTemplate(Request $request): array
    {
        $format = $this->format($request);
        app(SubscriptionTemplates::class)->reset($format, null);

        return ['format' => $format->value, 'overridden' => false];
    }

    private function announcementFields(JsonSchema $schema): array
    {
        return ['title' => $schema->string()->max(120)->required(), 'body' => $schema->string()->max(10000)->required()];
    }

    private function announcements(Request $request): array
    {
        Gate::authorize('viewAny', Announcement::class);
        $page = Announcement::latest('id')->simplePaginate(10, ['id', 'title', 'is_published', 'published_at'], 'page', $this->page($request));

        return $this->collection($page, $this->announcementSummary(...));
    }

    private function announcementSummary(Announcement $announcement): array
    {
        return [
            ...$announcement->only(['id', 'title', 'is_published']),
            'published_at' => $announcement->published_at?->toIso8601String(),
        ];
    }

    private function announcement(Request $request, Announcement $announcement): array
    {
        $telegram = app(TelegramAnnouncementService::class);

        return [
            ...$this->announcementSummary($announcement), 'body' => $announcement->body,
            'telegram_target_available' => $telegram->targetAvailable(),
            'telegram_preview' => $telegram->preview($announcement),
        ];
    }

    private function createAnnouncement(Request $request): array
    {
        Gate::authorize('create', Announcement::class);
        $data = FormRequestValidator::validate(SaveAnnouncementRequest::class, $request->all());
        $announcement = app(AnnouncementManagement::class)->create($request->user(), $data);

        return ['announcement_id' => $announcement->id, 'is_published' => false];
    }

    private function updateAnnouncement(Request $request, Announcement $announcement): array
    {
        $data = FormRequestValidator::validate(SaveAnnouncementRequest::class, $request->all());
        app(AnnouncementManagement::class)->update($request->user(), $announcement, $data);

        return ['announcement_id' => $announcement->id];
    }

    private function publish(Request $request, Announcement $announcement): array
    {
        $data = FormRequestValidator::validate(UpdateAnnouncementPublicationRequest::class, $request->all());

        return ['announcement_id' => $announcement->id, ...app(AnnouncementManagement::class)->setPublication($request->user(), $announcement, $data)];
    }

    private function historyFields(JsonSchema $schema, array $types): array
    {
        return [
            'type' => $schema->string()->enum($types),
            'start' => $schema->string()->format('date'),
            'end' => $schema->string()->format('date'),
            'page' => $schema->integer()->min(1),
        ];
    }

    private function history(Request $request, bool $failures): array
    {
        Gate::authorize('viewAny', User::class);
        $filters = FormRequestValidator::validate(OperationHistoryRequest::class, $request->all(), $failures ? 'operations.failures' : 'operations.index');
        ['records' => $records, 'timezone' => $timezone] = app(OperationHistory::class)->browse($filters, $failures);

        return ['business_timezone' => $timezone, ...$this->collection($records, function (object $row) use ($failures, $timezone): array {
            $record = [
                'id' => $row->id, 'type' => $row->type,
                'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone($timezone)->toIso8601String(),
            ];
            if ($failures) {
                return [...$record, 'task' => $row->type === 'schedule' ? (OperationHistory::TASKS[$row->task] ?? null) : null];
            }

            return [...$record, ...Arr::only((array) $row, ['object_id', 'actor_id', 'actor_username', 'action', 'changes'])];
        })];
    }

    private function subscriptionRequests(Request $request): array
    {
        Gate::authorize('viewAny', User::class);
        abort_unless(request()->isSecure(), 403);
        $filter = $request->validate(['member' => ['nullable', 'integer', 'min:1']]);
        ['records' => $records, 'timezone' => $timezone] = app(OperationHistory::class)->subscriptionRequests($filter, $this->page($request));

        return ['business_timezone' => $timezone, ...$this->collection($records, fn (object $row): array => [
            ...Arr::only((array) $row, ['id', 'user_id', 'username', 'format', 'status']),
            'is_legacy' => (bool) $row->is_legacy,
            'requested_at' => CarbonImmutable::parse($row->requested_at, 'UTC')->setTimezone($timezone)->toIso8601String(),
        ])];
    }

    private function calls(Request $request): array
    {
        $data = $request->validate([
            'token_id' => ['sometimes', 'integer:strict', 'min:1'],
            'source' => ['sometimes', Rule::in(['web', 'mcp'])],
            'tool' => ['sometimes', 'string', 'max:64'],
        ]);
        $webTools = ['token_issue', 'token_renew', 'token_revoke'];
        $page = AdminMcpCall::query()->where('actor_id', $request->user()->id)
            ->when($data['token_id'] ?? null, fn ($query, $id) => $query->where('admin_mcp_token_id', $id))
            ->when(($data['source'] ?? null) === 'web', fn ($query) => $query->whereIn('tool', $webTools))
            ->when(($data['source'] ?? null) === 'mcp', fn ($query) => $query->whereNotIn('tool', $webTools))
            ->when($data['tool'] ?? null, fn ($query, $tool) => $query->where('tool', $tool))
            ->latest('id')->simplePaginate(25, ['*'], 'page', $this->page($request));

        return $this->collection($page, fn (AdminMcpCall $call): array => [
            ...$call->only(['id', 'admin_mcp_token_id', 'tool', 'target_id', 'result_code']),
            'source' => in_array($call->tool, $webTools, true) ? 'web' : 'mcp',
            'created_at' => $call->created_at->toIso8601String(),
        ]);
    }

    private function page(Request $request): int
    {
        return $request->validate(['page' => ['sometimes', 'integer:strict', 'min:1', 'max:100000']])['page'] ?? 1;
    }

    private function collection(AbstractPaginator $page, callable $serialize): array
    {
        return ['rows' => $page->map($serialize)->all(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null];
    }
}
