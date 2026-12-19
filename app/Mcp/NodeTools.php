<?php

namespace App\Mcp;

use App\Enums\NodeProtocol;
use App\Http\Requests\SaveNodeRequest;
use App\Http\Requests\UpdateNodeApiKeyRequest;
use App\Http\Requests\UpdateNodeStatusRequest;
use App\Models\AccessGroup;
use App\Models\AdminMcpToken;
use App\Models\Certificate;
use App\Models\Node;
use App\Models\NodeSystemStatus;
use App\Models\Vps;
use App\NodeApi\OutboundRules;
use App\NodeApi\WarpConfig;
use App\Services\NodeDeployment;
use App\Services\NodeManagement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

class NodeTools
{
    public function __construct(
        private NodeManagement $nodes,
        private NodeDeployment $deployment,
        private AdminMcpAttachments $attachments,
    ) {
    }

    public function tools(): array
    {
        $id = fn (JsonSchema $schema): array => ['node_id' => $schema->integer()->min(1)->required()];
        $vpsId = fn (JsonSchema $schema): array => ['vps_id' => $schema->integer()->min(1)->required()];
        $node = AdminTool::model(Node::class, 'node_id', 'update');
        $vps = AdminTool::model(Vps::class, 'vps_id', 'view');
        $manage = [AdminMcpToken::MANAGE];
        $sensitive = [AdminMcpToken::SENSITIVE];

        return [
            new AdminTool('nodes_list', '按 VPS 和启停状态分页筛选节点，查看通信与系统状态。', $this->listing(...), fn (JsonSchema $schema): array => [
                'vps_id' => $schema->integer()->min(1),
                'status' => $schema->string()->enum(['active', 'inactive', 'all']),
                'page' => $schema->integer()->min(1)->max(100000),
            ]),
            new AdminTool('node_create_options', '查看可部署的 VPS、四种协议、访问组和托管证书。', $this->options(...), fn (JsonSchema $schema): array => [
                'vps_id' => $schema->integer()->min(1),
                'page' => $schema->integer()->min(1)->max(100000),
            ], targetArgument: 'vps_id'),
            new AdminTool('node_get', '查看节点当前参数、所属 VPS、可用访问组、证书和同步状态。', $this->get(...), $id, targetArgument: 'node_id', authorize: $node),
            new AdminTool('node_create', '在启用的 VPS 创建节点。初次保存时状态为停用。', $this->create(...), fn (JsonSchema $schema): array => [
                ...$vpsId($schema), ...$this->fields($schema),
            ], $manage, 'vps_id', $vps),
            new AdminTool('node_update', '保存节点协议参数、排序、倍率、访问组、证书或出站配置。已有节点的协议固定。', $this->update(...), fn (JsonSchema $schema): array => [
                ...$id($schema), ...$this->fields($schema),
            ], $manage, 'node_id', $node),
            new AdminTool('node_status_set', '启用或停用节点。启用前确认所属 VPS 已启用。', $this->setActive(...), fn (JsonSchema $schema): array => [
                ...$id($schema), 'is_active' => $schema->boolean()->required(),
            ], $manage, 'node_id', $node),
            new AdminTool('node_api_key_rotate', '生成或轮换节点 API Key。确认当前版本后旧密钥立即失效。', $this->rotateKey(...), fn (JsonSchema $schema): array => [
                ...$id($schema),
                'version' => $schema->integer()->min(0)->max(2147483646)->required(),
                'confirm_rotation' => $schema->boolean()->required(),
            ], $manage, 'node_id', $node),
            new AdminTool('node_deploy_get', '查询部署所需路径、目标版本和 systemd 实例。', $this->deploymentInfo(...), $id, targetArgument: 'node_id', authorize: $node),
            new AdminTool('node_install_script', '领取包含节点 API Key 的安装脚本短期附件。', $this->script(...), $id, $sensitive, 'node_id', $node),
            new AdminTool('node_api_config_get', '领取包含节点 API Key 的启动 JSON 短期附件。', $this->config(...), $id, $sensitive, 'node_id', $node),
        ];
    }

    private function fields(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(100)->required(),
            'protocol' => $schema->string()->enum(array_column(NodeProtocol::cases(), 'value'))->required(),
            'port' => $schema->integer()->min(1)->max(65535)->required(),
            'connect_address' => $schema->string()->max(253)->nullable(),
            'connect_port' => $schema->integer()->min(1)->max(65535)->nullable(),
            'server_name' => $schema->string()->max(253)->description('SNI 域名。')->required(),
            'handshake_address' => $schema->string()->max(253)->description('VLESS Reality 必填，目标域名或 IPv4。'),
            'handshake_port' => $schema->integer()->min(1)->max(65535)->description('VLESS Reality 必填。'),
            'hysteria2_obfs_action' => $schema->string()->enum(['set', 'rotate', 'disable'])->description('仅 Hysteria2。set 设置指定密码，rotate 自动生成新密码，disable 关闭。省略保留现状。'),
            'hysteria2_obfs_password' => $schema->string()->min(4)->max(256)->description('仅 set 时必填，通过 HTTPS 提交。不能包含空白、控制字符、逗号、分号或井号。'),
            'hysteria2_ports' => $schema->string()->max(11)->nullable()->description('Hysteria2 端口跳跃范围，例如 50001-54999。'),
            'hysteria2_up_mbps' => $schema->integer()->min(1)->max(100000)->nullable(),
            'hysteria2_down_mbps' => $schema->integer()->min(1)->max(100000)->nullable(),
            'certificate_id' => $schema->integer()->min(1)->nullable()->description('TLS 协议选择覆盖 SNI 的托管证书，或填写 VPS 上的证书和私钥路径。'),
            'tls_certificate_path' => $schema->string()->max(1024)->description('TLS 协议无托管证书时必填，绝对路径。'),
            'tls_private_key_path' => $schema->string()->max(1024)->description('TLS 协议无托管证书时必填，绝对路径。'),
            'sort_order' => $schema->integer()->min(0)->max(2147483647)->required(),
            'traffic_multiplier' => $schema->number()->min(0)->max(100)->description('最多两位小数。'),
            'access_group_ids' => $schema->array()->items($schema->integer()->min(1))->nullable(),
            'outbound_rules' => $schema->string()->max(OutboundRules::MAX_LENGTH)->nullable()->description('JSON 规则数组字符串，null 清空。'),
            'warp_profile' => $schema->string()->max(WarpConfig::MAX_PROFILE_LENGTH)->nullable()->description('提交包含私钥的 wgcf-profile.conf 需 HTTPS。'),
            'warp_reserved' => $schema->string()->max(64)->nullable(),
            'warp_mtu' => $schema->integer()->min(576)->max(1500)->nullable(),
            'warp_workers' => $schema->integer()->min(1)->max(16)->nullable(),
            'warp_persistent_keepalive' => $schema->integer()->min(0)->max(65535)->nullable(),
            'warp_ipv6_enabled' => $schema->boolean(),
            'warp_clear' => $schema->boolean(),
        ];
    }

    private function listing(Request $request): array
    {
        Gate::authorize('viewAny', Node::class);
        $input = $request->validate([
            'vps_id' => 'sometimes|integer:strict|min:1',
            'status' => 'sometimes|in:active,inactive,all',
            'page' => 'sometimes|integer:strict|min:1|max:100000',
        ]);
        $page = $this->nodes->listing($input['vps_id'] ?? null, $input['status'] ?? 'active')->simplePaginate(15, ['*'], 'page', $input['page'] ?? 1);

        return ['rows' => $page->map(self::summary(...))->all(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null];
    }

    private function options(Request $request): array
    {
        Gate::authorize('create', Node::class);
        $input = $request->validate(['vps_id' => 'sometimes|integer:strict|min:1', 'page' => 'sometimes|integer:strict|min:1|max:100000']);
        $vpsId = $input['vps_id'] ?? null;
        if ($vpsId !== null) {
            $vps = Vps::findOrFail($vpsId);
            Gate::authorize('view', $vps);
            abort_unless($vps->is_active, 409);
        }
        $hosts = $this->nodes->availableHosts()->when($vpsId, fn ($query) => $query->whereKey($vpsId))
            ->simplePaginate(15, ['*'], 'page', $input['page'] ?? 1);

        return [
            'vps' => $hosts->map(fn (Vps $vps): array => $vps->only(['id', 'name', 'public_address', 'nodes_count']))->all(),
            'next_page' => $hosts->hasMorePages() ? $hosts->currentPage() + 1 : null,
            'protocols' => array_map(fn (NodeProtocol $protocol): array => [
                'value' => $protocol->value, 'label' => $protocol->label(), 'transport' => $protocol->transport(),
            ], NodeProtocol::cases()),
            ...$this->selections(),
        ];
    }

    private function selections(array $selected = []): array
    {
        return [
            'access_groups' => $this->nodes->accessGroupOptions($selected)->map(fn (AccessGroup $group): array => $group->only(['id', 'name', 'is_active']))->all(),
            'certificates' => $this->nodes->certificateOptions()->map(fn (Certificate $certificate): array => [
                ...$certificate->only(['id', 'name', 'domains']),
                'expires_at' => $certificate->expires_at->toIso8601String(),
            ])->all(),
        ];
    }

    public static function summary(Node $node): array
    {
        return [
            ...$node->only(['id', 'name', 'vps_id', 'is_active', 'transport', 'sort_order', 'traffic_multiplier']),
            'protocol' => $node->protocol->value,
            'connection_address' => $node->connectionAddress(),
            'connection_port' => $node->connectionPort(),
            'inherits_address' => $node->connect_address === null,
            'access_group_ids' => $node->accessGroups->modelKeys(),
            'communicating' => $node->hasRecentCommunication(),
            'last_seen_at' => $node->last_seen_at?->toIso8601String(),
            'last_seen_ip' => $node->last_seen_ip,
            'system' => self::system($node->systemStatus),
        ];
    }

    private static function system(?NodeSystemStatus $system): ?array
    {
        if ($system === null) {
            return null;
        }

        return [
            ...$system->only([
                'agent_version', 'kernel_version', 'kernel_commit', 'hostname', 'os', 'kernel', 'arch',
                'virtualization', 'cpu_model', 'cpu_cores', 'cpu_physical_cores', 'cpu_mhz', 'uptime_seconds',
                'cpu_percent', 'load_one', 'load_five', 'load_fifteen', 'disk_error', 'process_threads', 'process_goroutines',
            ]),
            'memory_total_bytes' => (string) $system->memory_total_bytes,
            'memory_used_bytes' => (string) $system->memory_used_bytes,
            'memory_available_bytes' => (string) $system->memory_available_bytes,
            'swap_total_bytes' => (string) $system->swap_total_bytes,
            'swap_used_bytes' => (string) $system->swap_used_bytes,
            'process_rss_bytes' => (string) $system->process_rss_bytes,
            'disks' => $system->disks === null ? null : array_map(fn (array $disk): array => [
                'mount' => $disk['mount'],
                'total_bytes' => (string) $disk['total_bytes'],
                'used_bytes' => (string) $disk['used_bytes'],
                'available_bytes' => (string) $disk['available_bytes'],
            ], $system->disks),
            'sampled_at' => $system->sampled_at->toIso8601String(),
            'reported_at' => $system->reported_at->toIso8601String(),
        ];
    }

    private function get(Request $request, Node $node): array
    {
        $node->load(['vps', 'accessGroups', 'systemStatus']);

        return [
            ...self::summary($node),
            ...$node->only([
                'port', 'connect_address', 'connect_port', 'server_name', 'handshake_address', 'handshake_port',
                'reality_public_key', 'hysteria2_ports', 'hysteria2_up_mbps', 'hysteria2_down_mbps', 'certificate_id',
                'tls_certificate_path', 'tls_private_key_path', 'api_key_version', 'outbound_rules',
            ]),
            ...($node->protocol === NodeProtocol::Hysteria2 ? ['hysteria2_obfs_type' => $node->hysteria2ObfsType()] : []),
            'warp_summary' => WarpConfig::summary($node->warp_config),
            'api_key_rotated_at' => $node->api_key_rotated_at?->toIso8601String(),
            ...$this->selections($node->accessGroups->modelKeys()),
        ];
    }

    private function create(Request $request, Vps $vps): array
    {
        Gate::authorize('create', Node::class);
        $fields = $this->saveFields($request, ['vps' => $vps]);
        $node = $this->nodes->create($request->user(), $vps, $fields);

        return ['node_id' => $node->id, 'is_active' => $node->is_active, 'api_key_version' => $node->api_key_version];
    }

    private function update(Request $request, Node $node): array
    {
        $this->nodes->update($request->user(), $node, $this->saveFields($request, ['node' => $node]));

        return ['node_id' => $node->id];
    }

    private function saveFields(Request $request, array $models): array
    {
        $fields = FormRequestValidator::resolve(SaveNodeRequest::class, $request->all(), models: $models)->validated();
        abort_if(! request()->isSecure() && (filled($fields['warp_profile'] ?? null) || filled($fields['hysteria2_obfs_password'] ?? null)), 403);

        return $fields;
    }

    private function setActive(Request $request, Node $node): array
    {
        $fields = FormRequestValidator::validate(UpdateNodeStatusRequest::class, $request->all());
        $this->nodes->setActive($request->user(), $node, (bool) $fields['is_active']);

        return ['node_id' => $node->id, 'is_active' => $node->is_active];
    }

    private function rotateKey(Request $request, Node $node): array
    {
        $fields = FormRequestValidator::validate(UpdateNodeApiKeyRequest::class, $request->all());
        try {
            $this->nodes->rotateKey($request->user(), $node, (int) $fields['version']);
        } catch (ValidationException) {
            throw new AdminMcpOperationException('conflict', ['fields' => ['version']]);
        }

        return ['node_id' => $node->id, 'api_key_version' => $node->api_key_version];
    }

    private function deploymentInfo(Request $request, Node $node): array
    {
        $info = $this->deployment->details($node);

        return [
            'node_id' => $node->id,
            'vps_address' => $node->vps->public_address,
            'protocol' => $info['protocol']->value,
            'target_version' => $node->vps->nodeRelease?->version,
            'panel_url' => $info['panelUrl'],
            'config_path' => $info['configPath'],
            'state_path' => $info['statePath'],
            'service' => $info['unit'],
            'binary' => '/opt/nanmonee-node/current/bin/nanmonee-node',
            'api_key_version' => $node->api_key_version,
        ];
    }

    private function script(Request $request, Node $node, string $callId): array
    {
        abort_unless(request()->isSecure(), 403);

        return ['attachment' => $this->attachments->issue(
            $callId,
            'node-'.$node->id.'-install.sh',
            'text/x-shellscript',
            $this->deployment->script($node),
            $node
        )];
    }

    private function config(Request $request, Node $node, string $callId): array
    {
        abort_unless(request()->isSecure(), 403);
        $contents = json_encode($this->deployment->config($node), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return ['attachment' => $this->attachments->issue($callId, 'node-'.$node->id.'-api.json', 'application/json', $contents, $node)];
    }
}
