<?php

namespace App\Mcp;

use App\Enums\ProbeType;
use App\Models\AdminMcpToken;
use App\Models\Node;
use App\Models\OutboundRuleSet;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use App\Models\SiteOutboundSetting;
use App\Models\Vps;
use App\NodeApi\OutboundRules;
use App\Services\OutboundRuleSets;
use App\Services\ProbeTargets;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

class InfrastructureTools
{
    public function __construct(private OutboundRuleSets $rules, private ProbeTargets $probes)
    {
    }

    public function tools(): array
    {
        $manage = [AdminMcpToken::MANAGE];
        $ruleId = fn (JsonSchema $schema): array => ['rule_set_id' => $schema->integer()->min(1)->required()];
        $targetId = fn (JsonSchema $schema): array => ['probe_target_id' => $schema->integer()->min(1)->required()];
        $page = fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1)];

        return [
            new AdminTool('rule_sets_list', '列出 HTTPS 二进制规则集及启停状态。', $this->rulesList(...), $page),
            new AdminTool(
                'rule_set_get',
                '按 ID 查看规则集配置。',
                fn (Request $request, OutboundRuleSet $rule): array => $this->rule($rule),
                $ruleId,
                targetArgument: 'rule_set_id',
                authorize: fn (Request $request) => $this->ruleTarget($request)
            ),
            new AdminTool('rule_set_create', '登记 HTTPS 二进制规则集。', $this->createRule(...), $this->ruleFields(...), $manage),
            new AdminTool(
                'rule_set_update',
                '修改规则集标签、URL 或启停状态。有引用时须先移除引用才能改名或停用。',
                $this->updateRule(...),
                fn (JsonSchema $schema): array => [...$ruleId($schema), ...$this->ruleFields($schema)],
                $manage,
                'rule_set_id',
                fn (Request $request) => $this->ruleTarget($request)
            ),
            new AdminTool(
                'rule_set_delete',
                '删除无引用的规则集。',
                $this->deleteRule(...),
                $ruleId,
                $manage,
                'rule_set_id',
                fn (Request $request) => $this->ruleTarget($request, allowMissing: true)
            ),
            new AdminTool('site_outbound_rules_get', '读取全局出站规则。', $this->globalRules(...)),
            new AdminTool(
                'site_outbound_rules_update',
                '保存全局出站规则。提供 JSON 规则数组字符串，或 null 清空。',
                $this->updateGlobal(...),
                fn (JsonSchema $schema): array => ['outbound_rules' => $schema->string()->max(OutboundRules::MAX_LENGTH)->nullable()->required()],
                $manage
            ),
            new AdminTool('probe_targets_list', '分页查看全局探针地址与采样参数。', $this->probeList(...), $page),
            new AdminTool(
                'probe_target_get',
                '按 ID 查询一个全局探针地址。',
                fn (Request $request, ProbeTarget $target): array => $this->probe($target),
                $targetId,
                targetArgument: 'probe_target_id',
                authorize: fn (Request $request) => $this->probeTarget($request)
            ),
            new AdminTool('probe_target_create', '添加由启用节点测量的探针地址。', $this->createProbe(...), $this->probeFields(...), $manage),
            new AdminTool(
                'probe_target_update',
                '修改探针地址、协议、启停状态与排序。',
                $this->updateProbe(...),
                fn (JsonSchema $schema): array => [...$targetId($schema), ...$this->probeFields($schema)],
                $manage,
                'probe_target_id',
                fn (Request $request) => $this->probeTarget($request)
            ),
            new AdminTool(
                'probe_target_delete',
                '删除探针地址及对应的最新样本。',
                $this->deleteProbe(...),
                $targetId,
                $manage,
                'probe_target_id',
                fn (Request $request) => $this->probeTarget($request, allowMissing: true)
            ),
            new AdminTool(
                'probe_matrix_get',
                '查询启用节点对各探针地址上报的最新样本。',
                $this->matrix(...),
                fn (JsonSchema $schema): array => [...$page($schema), 'node_page' => $schema->integer()->min(1)]
            ),
        ];
    }

    private function ruleFields(JsonSchema $schema): array
    {
        return [
            'tag' => $schema->string()->max(64)->required(),
            'url' => $schema->string()->max(1024)->required(),
            'is_active' => $schema->boolean()->required(),
        ];
    }

    private function rulesList(Request $request): array
    {
        Gate::authorize('viewAny', Vps::class);
        $page = OutboundRuleSet::orderBy('tag')->orderBy('id')->simplePaginate(20, ['*'], 'page', $this->page($request));

        return $this->collection($page, $this->rule(...));
    }

    private function ruleTarget(Request $request, bool $allowMissing = false): ?OutboundRuleSet
    {
        Gate::authorize('viewAny', Vps::class);
        $args = $request->validate(['rule_set_id' => ['required', 'integer:strict', 'min:1']]);

        return $allowMissing ? OutboundRuleSet::find($args['rule_set_id']) : OutboundRuleSet::findOrFail($args['rule_set_id']);
    }

    private function rule(OutboundRuleSet $rule): array
    {
        return $rule->only(['id', 'tag', 'url', 'is_active']);
    }

    private function createRule(Request $request): array
    {
        Gate::authorize('viewAny', Vps::class);

        return ['rule_set_id' => $this->rules->save(new OutboundRuleSet(), $request->all())->id];
    }

    private function updateRule(Request $request, OutboundRuleSet $rule): array
    {
        try {
            $this->rules->save($rule, $request->all());
        } catch (ValidationException $exception) {
            abort_if(isset($exception->errors()['rule_set']), 409);

            throw $exception;
        }

        return ['rule_set_id' => $rule->id];
    }

    private function deleteRule(Request $request, ?OutboundRuleSet $rule): array
    {
        abort_if($rule === null, 404);
        try {
            $this->rules->remove($rule);
        } catch (ValidationException $exception) {
            abort_if(isset($exception->errors()['rule_set']), 409);

            throw $exception;
        }

        return ['rule_set_id' => $rule->id];
    }

    private function globalRules(): array
    {
        Gate::authorize('viewAny', Vps::class);

        return ['outbound_rules' => SiteOutboundSetting::findOrFail(1)->outbound_rules];
    }

    private function updateGlobal(Request $request): array
    {
        Gate::authorize('create', Vps::class);

        return ['operation_id' => $this->rules->saveGlobal($request->user(), $request->all())];
    }

    private function probeFields(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(64)->required(),
            'type' => $schema->string()->enum(array_column(ProbeType::cases(), 'value'))->required(),
            'target' => $schema->string()->max(255)->required()->description('主机名或地址，ICMP 不带端口。'),
            'interval_seconds' => $schema->integer()->min(10)->max(3600),
            'timeout_ms' => $schema->integer()->min(500)->max(10000),
            'sort_order' => $schema->integer()->min(0)->max(65535),
            'is_active' => $schema->boolean(),
        ];
    }

    private function probeList(Request $request): array
    {
        Gate::authorize('viewAny', Node::class);

        return $this->collection($this->probes->targets()->simplePaginate(15, ['*'], 'page', $this->page($request)), $this->probe(...));
    }

    private function probeTarget(Request $request, bool $allowMissing = false): ?ProbeTarget
    {
        Gate::authorize('viewAny', Node::class);
        $args = $request->validate(['probe_target_id' => ['required', 'integer:strict', 'min:1']]);

        return $allowMissing ? ProbeTarget::find($args['probe_target_id']) : ProbeTarget::findOrFail($args['probe_target_id']);
    }

    private function probe(ProbeTarget $target): array
    {
        return [
            ...$target->only(['id', 'name', 'target', 'interval_seconds', 'timeout_ms', 'sort_order', 'is_active']),
            'type' => $target->type->value,
        ];
    }

    private function createProbe(Request $request): array
    {
        Gate::authorize('viewAny', Node::class);

        return ['probe_target_id' => $this->probes->save(new ProbeTarget(), $request->all())->id];
    }

    private function updateProbe(Request $request, ProbeTarget $target): array
    {
        return ['probe_target_id' => $this->probes->save($target, $request->all())->id];
    }

    private function deleteProbe(Request $request, ?ProbeTarget $target): array
    {
        abort_if($target === null, 404);
        $this->probes->remove($target);

        return ['probe_target_id' => $target->id];
    }

    private function matrix(Request $request): array
    {
        Gate::authorize('viewAny', Node::class);
        $targets = $this->probes->targets()->simplePaginate(15, ['*'], 'page', $this->page($request));
        $nodes = $this->probes->nodes()->simplePaginate(25, ['id', 'name', 'vps_id'], 'node_page', $this->page($request, 'node_page'));
        $samples = $this->probes->samples($targets->getCollection(), $nodes->getCollection());

        return [
            'targets' => $this->collection($targets, $this->probe(...)),
            'nodes' => $this->collection($nodes, fn (Node $node): array => $node->only(['id', 'name', 'vps_id'])),
            'samples' => $samples->flatten(1)->sortBy(['probe_target_id', 'node_id'])->map(fn (ProbeResult $sample): array => [
                ...$sample->only(['probe_target_id', 'node_id', 'latency_ms', 'error']),
                'sampled_at' => $sample->sampled_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function page(Request $request, string $name = 'page'): int
    {
        return $request->validate([$name => ['sometimes', 'integer:strict', 'min:1', 'max:100000']])[$name] ?? 1;
    }

    private function collection(Paginator $page, callable $serialize): array
    {
        return ['rows' => $page->map($serialize)->all(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null];
    }
}
