<?php

namespace App\Mcp;

use App\Enums\ResetMode;
use App\Http\Requests\SaveAccessGroupRequest;
use App\Http\Requests\SavePlanRequest;
use App\Http\Requests\TrafficHistoryRequest;
use App\Http\Requests\UpdateAccessGroupStatusRequest;
use App\Http\Requests\UpdatePlanStatusRequest;
use App\Models\AccessGroup;
use App\Models\AdminMcpToken;
use App\Models\Plan;
use App\Models\User;
use App\Services\AccessGroupManagement;
use App\Services\PlanManagement;
use App\Services\TrafficHistory;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;

class PlanTools
{
    public function __construct(private PlanManagement $plans, private AccessGroupManagement $groups)
    {
    }

    public function tools(): array
    {
        $manage = [AdminMcpToken::MANAGE];
        $plan = AdminTool::model(Plan::class, 'plan_id', 'update');
        $group = AdminTool::model(AccessGroup::class, 'access_group_id', 'update');
        $pages = fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1)];
        $planId = fn (JsonSchema $schema): array => ['plan_id' => $schema->integer()->min(1)->required()];
        $groupId = fn (JsonSchema $schema): array => ['access_group_id' => $schema->integer()->min(1)->required()];
        $name = fn (JsonSchema $schema): array => ['name' => $schema->string()->max(100)->required()];
        $active = fn (JsonSchema $schema): array => ['is_active' => $schema->boolean()->required()];

        return [
            new AdminTool('plans_list', '分页查询套餐模板及已绑定的访问组。', $this->listPlans(...), $pages),
            new AdminTool('plan_options', '查询新套餐可选的重置周期与访问组。', $this->options(...), $pages),
            new AdminTool(
                'plan_get',
                '查看套餐详情及当前可选的访问组。',
                $this->showPlan(...),
                fn (JsonSchema $schema): array => [...$planId($schema), ...$pages($schema)],
                targetArgument: 'plan_id',
                authorize: $plan
            ),
            new AdminTool('plan_create', '新建套餐模板及访问组绑定。', $this->createPlan(...), $this->planFields(...), $manage),
            new AdminTool(
                'plan_update',
                '修改套餐模板。修改重置周期后重新计算下次重置时间。',
                $this->updatePlan(...),
                fn (JsonSchema $schema): array => [...$planId($schema), ...$this->planFields($schema)],
                $manage,
                'plan_id',
                $plan
            ),
            new AdminTool(
                'plan_status_set',
                '启用或停用套餐模板。',
                $this->setPlanStatus(...),
                fn (JsonSchema $schema): array => [...$planId($schema), ...$active($schema)],
                $manage,
                'plan_id',
                $plan
            ),
            new AdminTool('access_groups_list', '按页查询访问组。', $this->listGroups(...), $pages),
            new AdminTool(
                'access_group_get',
                '按 ID 查看访问组。',
                fn (Request $request, AccessGroup $group): array => $this->group($group),
                $groupId,
                targetArgument: 'access_group_id',
                authorize: $group
            ),
            new AdminTool('access_group_create', '新建并启用访问组。', $this->createGroup(...), $name, $manage),
            new AdminTool(
                'access_group_update',
                '修改访问组名称。',
                $this->updateGroup(...),
                fn (JsonSchema $schema): array => [...$groupId($schema), ...$name($schema)],
                $manage,
                'access_group_id',
                $group
            ),
            new AdminTool(
                'access_group_status_set',
                '启用或停用访问组。',
                $this->setGroupStatus(...),
                fn (JsonSchema $schema): array => [...$groupId($schema), ...$active($schema)],
                $manage,
                'access_group_id',
                $group
            ),
            new AdminTool(
                'traffic_history_get',
                '查询自然日、成员和节点的历史流量及汇总。字节数为十进制字符串。',
                $this->traffic(...),
                $this->trafficFields(...),
                targetArgument: 'user_id'
            ),
        ];
    }

    private function planFields(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(100)->required(),
            'quota_unlimited' => $schema->boolean()->description('周期限额必须为 false。')->required(),
            'quota_gib' => $schema->integer()->min(0)->max(2147483647)->description('weekly_monday 必填正整数周额度，按业务时区每周一零点重置。传统套餐允许 0。'),
            'five_hour_quota_gib' => $schema->integer()->min(1)->max(2147483647)->nullable()->description('仅 weekly_monday 可设置。省略或传 null 关闭 5 小时限额。'),
            'reset_mode' => $schema->string()->enum(array_column(ResetMode::cases(), 'value'))->required(),
            'access_group_ids' => $schema->array()->items($schema->integer()->min(1))->nullable(),
        ];
    }

    private function trafficFields(JsonSchema $schema): array
    {
        return [
            'range' => $schema->string()->enum(['recent7', 'recent30', 'month', 'custom']),
            'month' => $schema->string()->description('YYYY-MM'),
            'start' => $schema->string()->format('date'),
            'end' => $schema->string()->format('date'),
            'user_id' => $schema->integer()->min(1),
            'node_id' => $schema->integer()->min(1),
            'daily_page' => $schema->integer()->min(1),
            'members_page' => $schema->integer()->min(1),
            'nodes_page' => $schema->integer()->min(1),
        ];
    }

    private function listPlans(Request $request): array
    {
        Gate::authorize('viewAny', Plan::class);
        $page = Plan::with('accessGroups')->latest('id')->simplePaginate(15, ['*'], 'page', $this->page($request));

        return ['plans' => $page->map($this->plan(...))->all(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null];
    }

    private function options(Request $request, ?Plan $plan): array
    {
        if ($plan === null) {
            Gate::authorize('create', Plan::class);
        }

        $page = $this->plans->accessGroups($plan)->simplePaginate(15, ['id', 'name', 'is_active'], 'page', $this->page($request));

        return [
            'access_groups' => $page->map($this->group(...))->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
            'reset_modes' => array_map(fn (ResetMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], ResetMode::cases()),
        ];
    }

    private function showPlan(Request $request, Plan $plan): array
    {
        return ['plan' => $this->plan($plan), ...$this->options($request, $plan)];
    }

    private function createPlan(Request $request): array
    {
        Gate::authorize('create', Plan::class);
        $plan = $this->plans->create($request->user(), FormRequestValidator::validate(SavePlanRequest::class, $request->all()));

        return ['plan_id' => $plan->id];
    }

    private function updatePlan(Request $request, Plan $plan): array
    {
        $data = FormRequestValidator::validate(SavePlanRequest::class, $request->all());

        return ['plan_id' => $plan->id, 'operation_id' => $this->plans->update($request->user(), $plan, $data)];
    }

    private function setPlanStatus(Request $request, Plan $plan): array
    {
        $data = FormRequestValidator::validate(UpdatePlanStatusRequest::class, $request->all());
        $operation = $this->plans->setActive($request->user(), $plan, (bool) $data['is_active']);

        return ['plan_id' => $plan->id, 'is_active' => $plan->is_active, 'operation_id' => $operation];
    }

    private function listGroups(Request $request): array
    {
        Gate::authorize('viewAny', AccessGroup::class);
        $page = AccessGroup::latest('id')->simplePaginate(15, ['id', 'name', 'is_active'], 'page', $this->page($request));

        return ['access_groups' => $page->map($this->group(...))->all(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null];
    }

    private function createGroup(Request $request): array
    {
        Gate::authorize('create', AccessGroup::class);
        $data = FormRequestValidator::validate(SaveAccessGroupRequest::class, $request->all());

        return ['access_group_id' => $this->groups->create($request->user(), $data['name'])->id];
    }

    private function updateGroup(Request $request, AccessGroup $group): array
    {
        $data = FormRequestValidator::validate(SaveAccessGroupRequest::class, $request->all());

        return ['access_group_id' => $group->id, 'operation_id' => $this->groups->rename($request->user(), $group, $data['name'])];
    }

    private function setGroupStatus(Request $request, AccessGroup $group): array
    {
        $data = FormRequestValidator::validate(UpdateAccessGroupStatusRequest::class, $request->all());
        $operation = $this->groups->setActive($request->user(), $group, (bool) $data['is_active']);

        return ['access_group_id' => $group->id, 'is_active' => $group->is_active, 'operation_id' => $operation];
    }

    private function page(Request $request): int
    {
        return $request->validate(['page' => ['sometimes', 'integer:strict', 'min:1', 'max:100000']])['page'] ?? 1;
    }

    private function plan(Plan $plan): array
    {
        $quota = $plan->quotaBytes();
        $fiveHourQuota = $plan->fiveHourQuotaBytes();

        return [
            ...$plan->only(['id', 'name', 'quota_gib', 'five_hour_quota_gib', 'is_active']),
            'quota_unlimited' => $quota === null,
            'five_hour_quota_bytes' => $fiveHourQuota === null ? null : (string) $fiveHourQuota,
            'quota_bytes' => $quota === null ? null : (string) $quota,
            'reset_mode' => $plan->reset_mode->value,
            'access_group_ids' => $plan->accessGroups->sortBy('id')->pluck('id')->values()->all(),
        ];
    }

    private function group(AccessGroup $group): array
    {
        return $group->only(['id', 'name', 'is_active']);
    }

    private function traffic(Request $request): array
    {
        Gate::authorize('viewAny', User::class);
        $data = FormRequestValidator::validate(TrafficHistoryRequest::class, $request->all());
        $report = app(TrafficHistory::class)->report($request->user(), $data);

        return [
            'range' => $report['range'],
            'start' => $report['start'],
            'end' => $report['end'],
            'business_timezone' => $report['timezone'],
            'user_id' => $report['memberId'] === null ? null : (int) $report['memberId'],
            'node_id' => $report['nodeId'] === null ? null : (int) $report['nodeId'],
            'totals' => $report['totals'],
            'tables' => array_map(fn (LengthAwarePaginator $page): array => [
                'rows' => $page->items(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            ], $report['tables']),
        ];
    }
}
