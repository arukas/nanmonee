<?php

namespace App\Mcp;

use App\Http\Requests\ResetMemberUsageRequest;
use App\Http\Requests\SaveMemberAssignmentRequest;
use App\Models\AdminMcpToken;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Services\MemberAssignmentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;

class AssignmentTools
{
    public function __construct(private MemberAssignmentService $assignments)
    {
    }

    /** @return list<AdminTool> */
    public function tools(): array
    {
        return [
            new AdminTool(
                'member_assignment_get',
                '查询成员的套餐绑定、有效期和可选套餐。',
                $this->show(...),
                fn (JsonSchema $schema): array => [
                    ...$this->memberInput($schema),
                    'page' => $schema->integer()->min(1),
                ],
                targetArgument: 'member_id',
                authorize: $this->member(...),
            ),
            new AdminTool(
                'member_plan_assign',
                '首次绑定套餐、换套餐或修改有效期。换套餐时明确指定 usage_handling。',
                $this->save(...),
                fn (JsonSchema $schema): array => [
                    ...$this->memberInput($schema),
                    'plan_id' => $schema->integer()->min(1)->required(),
                    'business_timezone' => $schema->string()->required(),
                    'expires_at' => $schema->string()->nullable()->description('业务时区的 YYYY-MM-DDTHH:mm。留空表示长期有效。'),
                    'usage_handling' => $schema->string()->enum(['keep', 'reset'])->description('keep 保留本周期用量，reset 清零。'),
                ],
                [AdminMcpToken::MANAGE],
                'member_id',
                $this->member(...),
            ),
            new AdminTool(
                'member_assignment_revoke',
                '撤销成员的当前套餐分配，保留历史和已用量。',
                fn (Request $request, User $member): array => [
                    'member_id' => $member->id,
                    'operation_id' => $this->assignments->revoke($request->user(), $member),
                ],
                $this->memberInput(...),
                [AdminMcpToken::MANAGE],
                'member_id',
                $this->member(...),
            ),
            new AdminTool(
                'member_usage_reset',
                '确认清零成员当前周期的上传与下载用量，保留历史和有效期。',
                $this->reset(...),
                fn (JsonSchema $schema): array => [
                    ...$this->memberInput($schema),
                    'confirm_reset' => $schema->boolean()->required(),
                ],
                [AdminMcpToken::MANAGE],
                'member_id',
                $this->member(...),
            ),
        ];
    }

    private function memberInput(JsonSchema $schema): array
    {
        return ['member_id' => $schema->integer()->min(1)->required()];
    }

    private function member(Request $request): User
    {
        $data = $request->validate(['member_id' => ['required', 'integer:strict', 'min:1']]);
        $member = User::findOrFail($data['member_id']);
        Gate::authorize('update', $member);

        return $member;
    }

    private function show(Request $request, User $member): array
    {
        $data = $request->validate(['page' => ['sometimes', 'integer:strict', 'min:1', 'max:100000']]);
        $assignment = $member->assignment;
        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;
        $plans = Plan::query()->where('is_active', true)
            ->when($assignment !== null && $assignment->revoked_at === null, fn ($plans) => $plans->orWhere('id', $assignment->plan_id))
            ->orderBy('name')->orderBy('id')->simplePaginate(25, ['id', 'name', 'is_active'], 'page', $data['page'] ?? 1);

        return [
            'member_id' => $member->id,
            'business_timezone' => $timezone,
            'assignment' => $assignment === null ? null : [
                'id' => $assignment->id,
                'plan_id' => $assignment->plan_id,
                'assigned_at' => $assignment->assigned_at->setTimezone($timezone)->toIso8601String(),
                'expires_at' => $assignment->expires_at?->setTimezone($timezone)->toIso8601String(),
                'revoked_at' => $assignment->revoked_at?->setTimezone($timezone)->toIso8601String(),
            ],
            'selectable_plans' => $plans->map(fn (Plan $plan): array => $plan->only(['id', 'name', 'is_active']))->all(),
            'next_page' => $plans->hasMorePages() ? $plans->currentPage() + 1 : null,
        ];
    }

    private function save(Request $request, User $member): array
    {
        $data = FormRequestValidator::validate(SaveMemberAssignmentRequest::class, $request->all());

        return [
            'member_id' => $member->id,
            'usage_handling' => $data['usage_handling'] ?? 'keep',
            ...$this->assignments->save($request->user(), $member, $data, requireExplicitUsageHandling: true),
        ];
    }

    private function reset(Request $request, User $member): array
    {
        FormRequestValidator::validate(ResetMemberUsageRequest::class, $request->all());

        return [
            'member_id' => $member->id,
            'operation_id' => $this->assignments->resetUsage($request->user(), $member),
        ];
    }
}
