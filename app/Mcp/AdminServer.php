<?php

namespace App\Mcp;

use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use App\Models\User;
use App\Services\MemberUsageService;
use Brick\Math\BigInteger;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server;

class AdminServer extends Server
{
    protected string $name = 'Nanmonee Admin';

    protected string $version = '1.0.0';

    protected string $instructions = '使用面板签发的个人 Token。成员操作使用明确的成员 ID。当前用量按计费周期计算。';

    protected array $resources = [AdminAttachmentResource::class];

    protected function boot(): void
    {
        $this->tools = [
            new AdminTool('account_get', '查询当前管理员本人账号。', $this->account(...)),
            new AdminTool(
                'member_usage_get',
                '按成员 ID 查询当前计费周期的用量、剩余流量、5 小时限额与有效期。字节数为十进制字符串。',
                $this->memberUsage(...),
                fn (JsonSchema $schema): array => ['member_id' => $schema->integer()->min(1)->required()],
                targetArgument: 'member_id',
            ),
            new AdminTool(
                'mcp_call_get',
                '按调用编号查询本人 MCP 操作的状态和安全结果。',
                $this->call(...),
                fn (JsonSchema $schema): array => ['call_id' => $schema->string()->format('uuid')->required()],
                targetArgument: 'call_id',
            ),
            ...app(AssignmentTools::class)->tools(),
            ...app(MemberTools::class)->tools(),
            ...app(PlanTools::class)->tools(),
            ...app(SiteTools::class)->tools(),
            ...app(TelegramTools::class)->tools(),
            ...app(InfrastructureTools::class)->tools(),
            ...app(CertificateTools::class)->tools(),
            ...app(HorizonTools::class)->tools(),
            ...app(VpsTools::class)->tools(),
            ...app(NodeTools::class)->tools(),
            ...app(ReleaseTools::class)->tools(),
            ...app(UpgradeTools::class)->tools(),
            new AdminTool('account_help', '打开现有面板使用指南。', fn (): array => [
                'url' => rtrim(config('app.url'), '/').route('help', absolute: false),
            ]),
            new AdminTool(
                'account_password_change_request',
                '申请本人改密。请登录面板打开短期链接，在网页输入当前密码和新密码。',
                fn (Request $request, mixed $subject, string $id): array => [
                    'status' => 'awaiting_web',
                    'expires_at' => now()->addMinutes(10)->toIso8601String(),
                    'url' => rtrim(config('app.url'), '/').route('password.edit', ['mcp_call' => $id], absolute: false),
                ],
                scopes: [AdminMcpToken::MANAGE],
            ),
            new AdminTool(
                'attachment_get',
                '通过同一 Token 领取已签发的短期附件，适用于仅支持工具的客户端。',
                function (Request $request): array {
                    $input = $request->validate(['uri' => ['required', 'string', 'max:120']]);

                    return app(AdminMcpAttachments::class)->read($input['uri']);
                },
                fn (JsonSchema $schema): array => ['uri' => $schema->string()->max(120)->required()],
                [AdminMcpToken::SENSITIVE],
            ),
        ];
    }

    private function account(Request $request): array
    {
        $user = $request->user();

        return ['id' => $user->id, 'name' => $user->name, 'username' => $user->username];
    }

    private function call(Request $request): array
    {
        $data = $request->validate(['call_id' => ['required', 'uuid']]);
        $call = AdminMcpCall::query()->where('actor_id', $request->user()->id)->findOrFail($data['call_id']);

        return ['call' => [
            'id' => $call->id,
            'tool' => $call->tool,
            'target_id' => $call->target_id,
            'result_code' => $call->result_code,
            'result' => $call->result,
            'created_at' => $call->created_at->toIso8601String(),
            'updated_at' => $call->updated_at->toIso8601String(),
        ]];
    }

    private function memberUsage(Request $request): array
    {
        $data = $request->validate(['member_id' => ['required', 'integer:strict', 'min:1']]);
        $member = User::findOrFail($data['member_id']);
        Gate::authorize('update', $member);

        $summary = app(MemberUsageService::class)->summary($member);
        $assignment = $summary['assignment'];
        $timezone = $summary['settings']->business_timezone;
        $window = $summary['five_hour'];

        return [
            'member_id' => $member->id,
            'plan_id' => $assignment?->plan_id,
            'business_timezone' => $timezone,
            'quota_bytes' => $assignment?->quotaBytes() === null ? null : (string) $assignment->quotaBytes(),
            'used_bytes' => (string) BigInteger::of($summary['upload_bytes'])->plus($summary['download_bytes']),
            'remaining_bytes' => $summary['remaining_bytes'] === null ? null : (string) $summary['remaining_bytes'],
            'status' => $summary['status'],
            'active' => $summary['active'],
            'reset_mode' => $summary['effective_reset_mode']?->value,
            'reset_due' => $summary['reset_due'],
            'five_hour_quota_bytes' => $window === null ? null : (string) $window['quota'],
            'five_hour_used_bytes' => $window === null ? null : (string) $window['used'],
            'five_hour_remaining_bytes' => $window === null ? null : (string) $window['remaining'],
            'five_hour_resets_at' => ($window['resets_at'] ?? null)?->setTimezone($timezone)->toIso8601String(),
            'next_reset_at' => ($summary['weekly_reset_at'] ?? $assignment?->next_reset_at)?->setTimezone($timezone)->toIso8601String(),
            'expires_at' => $assignment?->expires_at?->setTimezone($timezone)->toIso8601String(),
        ];
    }
}
