<?php

namespace App\Mcp;

use App\Http\Requests\SaveVpsRequest;
use App\Http\Requests\UpdateVpsStatusRequest;
use App\Models\AdminMcpToken;
use App\Models\Node;
use App\Models\NodeSystemStatus;
use App\Models\ProbeResult;
use App\Models\Vps;
use App\Services\VpsManagement;
use App\Services\VpsNetworkManagement;
use App\Services\VpsUnlock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;

class VpsTools
{
    public function __construct(
        private VpsManagement $vps,
        private VpsNetworkManagement $network,
        private AdminMcpAttachments $attachments,
    ) {
    }

    public function tools(): array
    {
        $id = fn (JsonSchema $schema): array => ['vps_id' => $schema->integer()->min(1)->required()];
        $view = AdminTool::model(Vps::class, 'vps_id', 'view');
        $update = AdminTool::model(Vps::class, 'vps_id', 'update');
        $manage = [AdminMcpToken::MANAGE];

        return [
            new AdminTool('vps_list', '分页筛选 VPS 及节点通信数量。', $this->listing(...), fn (JsonSchema $schema): array => [
                'status' => $schema->string()->enum(['active', 'inactive', 'all']),
                'page' => $schema->integer()->min(1)->max(100000),
            ]),
            new AdminTool('vps_get', '查看 VPS、所属节点、系统、近期探测、网络和解锁详情。用 traffic_history_get 按所属节点 ID 查询流量。', $this->details(...), $id, targetArgument: 'vps_id', authorize: $view),
            new AdminTool('vps_create', '创建启用的 VPS。', $this->create(...), $this->fields(...), $manage),
            new AdminTool('vps_update', '更新 VPS 名称、备注及公网地址，返回受影响的继承地址节点数。', $this->update(...), fn (JsonSchema $schema): array => [...$id($schema), ...$this->fields($schema)], $manage, 'vps_id', $update),
            new AdminTool('vps_status_set', '启用或停用 VPS。停用时同时停用所属节点，返回实际停用数。', $this->setActive(...), fn (JsonSchema $schema): array => [
                ...$id($schema), 'is_active' => $schema->boolean()->required(),
            ], $manage, 'vps_id', $update),
            new AdminTool('vps_network_get', '读取最近的公开网络查询与本机探针上报。', fn (Request $request, Vps $vps): array => $this->networkDetails($vps), $id, targetArgument: 'vps_id', authorize: $view),
            new AdminTool('vps_network_refresh', '提交 VPS 公开网络查询。稍后用 vps_network_get 查看结果。', $this->refreshNetwork(...), $id, $manage, 'vps_id', $update),
            new AdminTool('vps_network_script', '签发并替换 VPS 探针凭证，以短期附件提供探针脚本。', $this->issueProbe(...), $id, [AdminMcpToken::MANAGE, AdminMcpToken::SENSITIVE], 'vps_id', $update),
            new AdminTool('vps_unlock_get', '读取当前 VPS 检测请求、代表节点和各服务解锁结果。', fn (Request $request, Vps $vps): array => $this->unlock($vps), $id, targetArgument: 'vps_id', authorize: $view),
            new AdminTool('vps_unlock_refresh', '请求在线节点检测 VPS 解锁情况。用 vps_unlock_get 查看回报。', $this->refreshUnlock(...), $id, $manage, 'vps_id', $update),
        ];
    }

    private function fields(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(100)->required(),
            'public_address' => $schema->string()->max(253)->required(),
            'notes' => $schema->string()->max(1000)->nullable(),
        ];
    }

    private function listing(Request $request): array
    {
        Gate::authorize('viewAny', Vps::class);
        $input = $request->validate(['status' => 'sometimes|in:active,inactive,all', 'page' => 'sometimes|integer:strict|min:1|max:100000']);
        $page = $this->vps->listing($input['status'] ?? 'active')->simplePaginate(15, ['*'], 'page', $input['page'] ?? 1);

        return [
            'rows' => $page->map(fn (Vps $vps): array => $vps->only(['id', 'name', 'public_address', 'is_active', 'nodes_count', 'communicating_nodes_count']))->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ];
    }

    private function details(Request $request, Vps $vps): array
    {
        $details = $this->vps->details($vps);

        return [
            ...$vps->only(['id', 'name', 'public_address', 'notes', 'is_active']),
            'business_timezone' => $details['businessTimezone'],
            'active_nodes_count' => $details['activeNodesCount'],
            'inherited_nodes_count' => $details['inheritedCount'],
            'nodes' => $vps->nodes->map(fn (Node $node): array => [
                ...$node->only(['id', 'name', 'is_active', 'transport', 'sort_order']),
                'protocol' => $node->protocol->value,
                'connection_address' => $node->connectionAddress(),
                'connection_port' => $node->connectionPort(),
                'inherits_address' => $node->connect_address === null,
                'access_group_ids' => $node->accessGroups->modelKeys(),
                'communicating' => $node->hasRecentCommunication(),
                'last_seen_at' => $node->last_seen_at?->toIso8601String(),
                'system' => self::system($node->systemStatus),
            ])->all(),
            'probe_targets' => $details['probeTargets']->map(fn ($target): array => $target->only(['id', 'name', 'type', 'target']))->all(),
            'probe_results' => $details['probeResults']->flatten(1)->map(fn (ProbeResult $result): array => [
                ...$result->only(['probe_target_id', 'node_id', 'latency_ms', 'error']),
                'sampled_at' => $result->sampled_at->toIso8601String(),
            ])->values()->all(),
            'network' => $this->networkDetails($vps),
            'unlock' => $this->unlock($vps, $details['hasUnlockCapableNode']),
        ];
    }

    public static function system(?NodeSystemStatus $system): ?array
    {
        if ($system === null) {
            return null;
        }

        return [
            ...$system->only([
                'agent_version', 'kernel_version', 'kernel_commit', 'hostname', 'os', 'kernel',
                'arch', 'virtualization', 'cpu_model', 'cpu_cores', 'cpu_physical_cores', 'cpu_mhz',
                'uptime_seconds', 'cpu_percent', 'load_one', 'load_five', 'load_fifteen',
                'memory_total_bytes', 'memory_used_bytes', 'memory_available_bytes', 'swap_total_bytes',
                'swap_used_bytes', 'disks', 'disk_error', 'process_rss_bytes', 'process_threads', 'process_goroutines',
            ]),
            'sampled_at' => $system->sampled_at->toIso8601String(),
            'reported_at' => $system->reported_at->toIso8601String(),
        ];
    }

    private function create(Request $request): array
    {
        Gate::authorize('create', Vps::class);
        $fields = FormRequestValidator::validate(SaveVpsRequest::class, $request->all());

        return ['vps_id' => $this->vps->create($request->user(), $fields)->id];
    }

    private function update(Request $request, Vps $vps): array
    {
        $fields = FormRequestValidator::resolve(SaveVpsRequest::class, $request->all(), models: ['vps' => $vps])->validated();

        return ['vps_id' => $vps->id, 'affected_inherited_nodes' => $this->vps->update($request->user(), $vps, $fields)];
    }

    private function setActive(Request $request, Vps $vps): array
    {
        $fields = FormRequestValidator::validate(UpdateVpsStatusRequest::class, $request->all());

        return [
            'vps_id' => $vps->id,
            ...$this->vps->setActive($request->user(), $vps, (bool) $fields['is_active']),
            'is_active' => $vps->is_active,
        ];
    }

    private function networkDetails(Vps $vps): array
    {
        return [
            'vps_id' => $vps->id,
            'snapshot' => $vps->network_snapshot === null ? null : Arr::only($vps->network_snapshot, ['ip', 'checked_at', 'asn', 'profile', 'tier1', 'latency']),
            'measurement' => $vps->network_measurement === null ? null : Arr::only($vps->network_measurement, ['sampled_at', 'egress_ip', 'carriers']),
            'measured_at' => $vps->network_measured_at?->toIso8601String(),
        ];
    }

    private function refreshNetwork(Request $request, Vps $vps): array
    {
        if (! $this->network->refresh($vps)) {
            throw new AdminMcpOperationException('rate_limited', ['retry_after_seconds' => $this->network->retryAfter($vps)]);
        }

        return ['vps_id' => $vps->id, 'status' => 'queued'];
    }

    private function issueProbe(Request $request, Vps $vps, string $callId): array
    {
        abort_unless(request()->isSecure(), 403);
        $script = $this->network->issueProbe($request->user(), $vps);

        return ['vps_id' => $vps->id, 'attachment' => $this->attachments->issue(
            $callId,
            'vps-'.$vps->id.'-network-probe.py',
            'text/x-python',
            $script,
            $vps,
            [AdminMcpToken::MANAGE]
        )];
    }

    private function unlock(Vps $vps, ?bool $capable = null): array
    {
        $snapshot = $vps->unlock_snapshot;
        $services = [];
        foreach (VpsUnlock::services() as $key => $labels) {
            $pair = $snapshot['services'][$key] ?? [];
            $services[$key] = [
                ...$labels,
                'ipv4' => VpsUnlock::presentEntry(is_array($pair['ipv4'] ?? null) ? $pair['ipv4'] : null, $key),
                'ipv6' => VpsUnlock::presentEntry(is_array($pair['ipv6'] ?? null) ? $pair['ipv6'] : null, $key),
            ];
        }

        return [
            'vps_id' => $vps->id,
            'capable_online_node' => $capable ?? VpsUnlock::hasCapableOnlineNode($vps),
            'pending' => $vps->hasPendingUnlockCheck(),
            'requested_at' => $vps->unlock_check_requested_at?->toIso8601String(),
            'checked_at' => $vps->unlock_checked_at?->toIso8601String(),
            'stale' => VpsUnlock::isStale($vps->unlock_checked_at),
            'reported_by_node_id' => $snapshot['reported_by_node_id'] ?? null,
            'agent_version' => $snapshot['agent_version'] ?? null,
            'egress_ipv4' => $snapshot['egress_ipv4'] ?? null,
            'egress_ipv6' => $snapshot['egress_ipv6'] ?? null,
            'services' => $services,
        ];
    }

    private function refreshUnlock(Request $request, Vps $vps): array
    {
        $result = VpsUnlock::requestRefresh($request->user(), $vps);
        if ($result['status'] !== 'queued') {
            throw new AdminMcpOperationException($result['status'], Arr::except($result, ['status']));
        }

        return ['vps_id' => $vps->id, ...$result];
    }
}
