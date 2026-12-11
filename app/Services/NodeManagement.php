<?php

namespace App\Services;

use App\Enums\NodeProtocol;
use App\Models\AccessGroup;
use App\Models\Certificate;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\User;
use App\Models\Vps;
use App\NodeApi\OutboundRules;
use App\NodeApi\WarpConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NodeManagement
{
    public function listing(?int $vpsId, string $status): Builder
    {
        return Node::query()->with(['vps.nodeRelease', 'accessGroups', 'systemStatus'])
            ->when($vpsId, fn ($query) => $query->where('vps_id', $vpsId))
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('sort_order')->orderBy('id');
    }

    public function availableHosts(): Builder
    {
        return Vps::where('is_active', true)->withCount('nodes')->orderBy('name')->orderBy('id');
    }

    public function accessGroupOptions(array $selected = []): Collection
    {
        return AccessGroup::where('is_active', true)->orWhereIn('id', $selected)->orderBy('name')->orderBy('id')->get();
    }

    public function certificateOptions(): Collection
    {
        return Certificate::query()->where('status', 'active')->where('expires_at', '>', now())
            ->whereNotNull('certificate_pem')->whereNotNull('private_key_pem')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'source', 'domains', 'expires_at']);
    }

    public function create(User $actor, Vps $vps, array $fields): Node
    {
        $data = $this->nodeData($fields);
        $protocol = NodeProtocol::from($data['protocol']);
        try {
            return DB::transaction(function () use ($actor, $vps, $data, $protocol, $fields): Node {
                DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
                $vps->refresh();
                if (! $vps->is_active) {
                    throw ValidationException::withMessages(['vps' => '该 VPS 已停用，请先启用后再新建节点。']);
                }
                if (OutboundRules::ruleSetTags($data['outbound_rules'] ?? []) !== []) {
                    $sets = app(OutboundRuleSets::class);
                    $sets->lock();
                    $sets->validateReferences($data['outbound_rules']);
                }
                $this->assertPortAvailable($vps, $protocol, $data['port']);

                $node = new Node([...$data, 'is_active' => false]);
                $node->vps_id = $vps->id;
                if ($protocol->usesReality()) {
                    $keyPair = sodium_crypto_box_keypair();
                    $node->forceFill([
                        'reality_private_key' => sodium_bin2base64(sodium_crypto_box_secretkey($keyPair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                        'reality_public_key' => sodium_bin2base64(sodium_crypto_box_publickey($keyPair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                        'reality_short_id' => bin2hex(random_bytes(8)),
                    ]);
                }
                $this->generateApiKey($node);
                $node->save();
                $ids = app(AccessGroupSelection::class)->validate($fields['access_group_ids'] ?? [], []);
                $node->accessGroups()->sync($ids);
                $this->recordOperation($actor, $node, 'created');

                return $node;
            }, 5);
        } catch (QueryException $exception) {
            $this->portConflict($exception, $protocol);
        }
    }

    public function update(User $actor, Node $node, array $fields): void
    {
        try {
            DB::transaction(function () use ($actor, $node, $fields): void {
                if (array_key_exists('outbound_rules', $fields)) {
                    app(OutboundRuleSets::class)->lock();
                }
                // Acquire SQLite's writer lock before reading the node and group status.
                DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
                $node->refresh();
                $data = $this->nodeData($fields, $node);
                app(OutboundRuleSets::class)->validateReferences($data['outbound_rules'] ?? []);
                if ($node->getRawOriginal('protocol') !== $fields['protocol']) {
                    throw ValidationException::withMessages(['protocol' => '已有节点不能更换协议，请新建节点。']);
                }
                $before = $node->auditSnapshot();
                $ids = array_key_exists('access_group_ids', $fields)
                    ? app(AccessGroupSelection::class)->validate($fields['access_group_ids'] ?? [], $before['access_group_ids'])
                    : $before['access_group_ids'];
                $node->fill($data);
                if ($node->isDirty('port')) {
                    $this->assertPortAvailable($node->vps, $node->protocol, (int) $node->port, $node->id);
                }

                if ($node->isDirty() || $ids !== $before['access_group_ids']) {
                    $node->save();
                    $node->accessGroups()->sync($ids);
                    $rotated = $node->wasChanged('hysteria2_obfs_password') && ($before['hysteria2_obfs_type'] ?? null) === 'salamander'
                        && $node->hysteria2ObfsType() === 'salamander';
                    $this->recordOperation($actor, $node, $rotated ? 'obfs_rotated' : 'updated', $before);
                }
            }, 5);
        } catch (QueryException $exception) {
            $this->portConflict($exception, NodeProtocol::from($fields['protocol']));
        }
    }

    public function setActive(User $actor, Node $node, bool $targetActive): void
    {
        DB::transaction(function () use ($actor, $node, $targetActive): void {
            // Lock the owning VPS before the node so this matches VpsManagement::setActive lock order.
            DB::table('vps')->where('id', $node->vps_id)->update(['id' => DB::raw('id')]);
            DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
            $node->refresh();
            if ($targetActive && ! $node->vps()->value('is_active')) {
                throw ValidationException::withMessages(['is_active' => '所属 VPS 已停用，请先启用该 VPS 后再启用节点。']);
            }
            $before = $node->auditSnapshot();
            $node->is_active = $targetActive;

            if ($node->isDirty()) {
                $node->save();
                $this->recordOperation($actor, $node, $node->is_active ? 'enabled' : 'disabled', $before);
            }
        }, 5);
    }

    public function rotateKey(User $actor, Node $node, int $version): void
    {
        DB::transaction(function () use ($actor, $node, $version): void {
            DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
            $node->refresh();
            if ($node->api_key_version !== $version) {
                throw ValidationException::withMessages(['version' => '节点密钥已变更，请刷新页面后重新确认。']);
            }
            $before = $node->auditSnapshot();
            $this->generateApiKey($node);
            $node->save();
            $this->recordOperation($actor, $node, $before['api_key_version'] ? 'api_key_rotated' : 'api_key_created', $before);
        }, 5);
    }

    private function generateApiKey(Node $node): void
    {
        $key = bin2hex(random_bytes(32));
        $node->forceFill(['api_key' => $key, 'api_key_hash' => hash('sha256', $key),
            'api_key_version' => ($node->api_key_version ?? 0) + 1, 'api_key_rotated_at' => now()]);
    }

    private function nodeData(array $validated, ?Node $existingNode = null): array
    {
        $data = Arr::only($validated, ['name', 'protocol', 'port', 'connect_address', 'connect_port', 'hysteria2_ports', 'hysteria2_up_mbps', 'hysteria2_down_mbps', 'server_name', 'handshake_address', 'handshake_port', 'certificate_id', 'tls_certificate_path', 'tls_private_key_path', 'traffic_multiplier', 'sort_order']);
        if ($action = $validated['hysteria2_obfs_action'] ?? null) {
            $data['hysteria2_obfs_password'] = match ($action) {
                'set' => $validated['hysteria2_obfs_password'],
                'rotate' => bin2hex(random_bytes(32)),
                'disable' => null,
            };
        }
        $data['port'] = (int) $data['port'];
        $data['sort_order'] = (int) $data['sort_order'];
        foreach (['hysteria2_up_mbps', 'hysteria2_down_mbps'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = (int) $data[$field];
            }
        }
        if (! empty($data['certificate_id'])) {
            $data['tls_certificate_path'] = null;
            $data['tls_private_key_path'] = null;
        }
        if (array_key_exists('handshake_port', $data) && $data['handshake_port'] !== null) {
            $data['handshake_port'] = (int) $data['handshake_port'];
        }
        if (array_key_exists('outbound_rules', $validated)) {
            $data['outbound_rules'] = OutboundRules::parse($validated['outbound_rules'], allowRoute: true) ?: null;
        }

        $warpResult = $this->resolveWarpConfig($validated, $existingNode?->warp_config);
        if ($warpResult['provided']) {
            $data['warp_config'] = $warpResult['config'];
        }

        $effectiveRules = array_key_exists('outbound_rules', $data)
            ? ($data['outbound_rules'] ?? [])
            : ($existingNode?->outbound_rules ?? []);
        $effectiveWarp = $warpResult['provided'] ? $warpResult['config'] : $existingNode?->warp_config;

        if (OutboundRules::usesWarpOutbound($effectiveRules) && $effectiveWarp === null) {
            throw ValidationException::withMessages([
                'outbound_rules' => '节点规则包含 warp 出站，请先为本节点配置 WARP 凭据（粘贴 wgcf-profile.conf）。',
            ]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>|null  $existing
     * @return array{provided: bool, config: array<string, mixed>|null}
     */
    private function resolveWarpConfig(array $validated, ?array $existing): array
    {
        if (! empty($validated['warp_clear'])) {
            return ['provided' => true, 'config' => null];
        }

        $profile = is_string($validated['warp_profile'] ?? null) ? trim($validated['warp_profile']) : '';
        $overrides = [];
        if (array_key_exists('warp_mtu', $validated) && $validated['warp_mtu'] !== null && $validated['warp_mtu'] !== '') {
            $overrides['mtu'] = (int) $validated['warp_mtu'];
        }
        if (array_key_exists('warp_workers', $validated) && $validated['warp_workers'] !== null && $validated['warp_workers'] !== '') {
            $overrides['workers'] = (int) $validated['warp_workers'];
        }
        if (array_key_exists('warp_persistent_keepalive', $validated) && $validated['warp_persistent_keepalive'] !== null && $validated['warp_persistent_keepalive'] !== '') {
            $overrides['persistent_keepalive'] = (int) $validated['warp_persistent_keepalive'];
        }
        if (array_key_exists('warp_reserved', $validated) && is_string($validated['warp_reserved']) && trim($validated['warp_reserved']) !== '') {
            $overrides['reserved'] = $validated['warp_reserved'];
        }
        if (array_key_exists('warp_ipv6_enabled', $validated)) {
            $overrides['ipv6_enabled'] = (bool) $validated['warp_ipv6_enabled'];
        }

        if ($profile !== '') {
            return ['provided' => true, 'config' => WarpConfig::fromProfile($profile, $overrides)];
        }

        if ($existing !== null) {
            if ($overrides === []) {
                return ['provided' => false, 'config' => $existing];
            }
            $updated = WarpConfig::updateOptions($existing, $overrides);

            return ['provided' => $updated !== $existing, 'config' => $updated];
        }

        $hasExplicitTuning = isset($overrides['mtu']) || isset($overrides['workers']) || isset($overrides['persistent_keepalive'])
            || isset($overrides['reserved']) || ! empty($overrides['ipv6_enabled']);
        if ($hasExplicitTuning) {
            throw ValidationException::withMessages([
                'warp_profile' => '首次启用 WARP 须粘贴 wgcf-profile.conf 内容。',
            ]);
        }

        return ['provided' => false, 'config' => null];
    }

    private function assertPortAvailable(Vps $vps, NodeProtocol $protocol, int $port, ?int $ignoreNodeId = null): void
    {
        $taken = Node::query()->where('vps_id', $vps->id)->where('transport', $protocol->transport())
            ->where('port', $port)->when($ignoreNodeId, fn ($query) => $query->where('id', '<>', $ignoreNodeId))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['port' => $this->portConflictMessage($protocol)]);
        }
    }

    private function portConflict(QueryException $exception, NodeProtocol $protocol): never
    {
        $message = $exception->getMessage();
        if (! str_contains($message, 'nodes_vps_transport_port_unique') && ! str_contains($message, 'nodes.vps_id, nodes.transport, nodes.port')) {
            throw $exception;
        }
        throw ValidationException::withMessages(['port' => $this->portConflictMessage($protocol)]);
    }

    private function portConflictMessage(NodeProtocol $protocol): string
    {
        return '同一 VPS 的 '.strtoupper($protocol->transport()).' 端口已被其他节点占用（停用节点也保留端口），请更换端口。';
    }

    private function recordOperation(User $actor, Node $node, string $action, ?array $before = null): void
    {
        NodeOperation::create([
            'node_id' => $node->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $node->auditSnapshot(),
        ]);
    }
}
