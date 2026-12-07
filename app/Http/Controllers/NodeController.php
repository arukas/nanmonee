<?php

namespace App\Http\Controllers;

use App\Enums\NodeProtocol;
use App\Http\Requests\SaveNodeRequest;
use App\Http\Requests\UpdateNodeApiKeyRequest;
use App\Http\Requests\UpdateNodeStatusRequest;
use App\Models\AccessGroup;
use App\Models\Certificate;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Models\Vps;
use App\NodeApi\BootstrapConfig as GoBootstrapConfig;
use App\NodeApi\OutboundRules;
use App\NodeApi\WarpConfig;
use App\Services\AccessGroupSelection;
use App\Services\NodeInstallScript;
use App\Services\OutboundRuleSets;
use App\Services\VpsUnlock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NodeController extends Controller
{
    public function index(Request $request): View
    {
        $vpsId = filter_var($request->query('vps_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $rawStatus = $request->query('status');
        $status = is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive', 'all'], true) ? $rawStatus : 'active';

        return view('nodes.index', [
            'nodes' => Node::query()->with(['vps.nodeRelease', 'accessGroups', 'systemStatus'])
                ->when($vpsId, fn ($query) => $query->where('vps_id', $vpsId))
                ->when($status === 'active', fn ($query) => $query->where('is_active', true))
                ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
                ->orderBy('sort_order')->orderBy('id')->paginate(15)->withQueryString(),
            'vpsList' => Vps::orderBy('name')->orderBy('id')->get(),
            'selectedVps' => $vpsId,
            'selectedStatus' => $status,
        ]);
    }

    public function create(): View
    {
        return view('nodes.create', ['vpsList' => Vps::where('is_active', true)->withCount('nodes')->orderBy('name')->orderBy('id')->get()]);
    }

    public function createForVps(Vps $vps): View|RedirectResponse
    {
        if (! $vps->is_active) {
            return redirect()->route('vps.show', $vps)->withErrors(['vps' => '该 VPS 已停用，请先启用后再新建节点。']);
        }

        return view('nodes.form', [
            'node' => new Node(),
            'vps' => $vps,
            'accessGroups' => AccessGroup::where('is_active', true)->orderBy('name')->orderBy('id')->get(),
            'certificates' => $this->certificateOptions(),
        ]);
    }

    public function store(SaveNodeRequest $request, Vps $vps): RedirectResponse
    {
        $data = $this->nodeData($request);
        try {
            $node = DB::transaction(function () use ($request, $vps, $data): Node {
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
                $protocol = NodeProtocol::from($request->validated('protocol'));
                $this->assertPortAvailable($vps, $protocol, (int) $request->validated('port'));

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
                $ids = app(AccessGroupSelection::class)->validate($request->validated('access_group_ids') ?? [], []);
                $node->accessGroups()->sync($ids);
                $this->recordOperation($request->user(), $node, 'created');

                return $node;
            }, 5);
        } catch (QueryException $exception) {
            $this->portConflict($exception);
        }

        return redirect()->route('nodes.edit', $node)->with('status', '节点配置已创建，默认为停用。');
    }

    public function edit(Node $node): View
    {
        $node->load(['vps.nodes', 'accessGroups']);
        $ids = $node->accessGroups->modelKeys();
        $accessGroups = AccessGroup::where('is_active', true)->orWhereIn('id', $ids)->orderBy('name')->orderBy('id')->get();
        $reporterId = $node->vps->unlock_snapshot['reported_by_node_id'] ?? null;
        $unlockReporterName = is_int($reporterId)
            ? ($node->vps->nodes->firstWhere('id', $reporterId)?->name ?? '#'.$reporterId)
            : null;

        return view('nodes.form', [
            ...compact('node', 'accessGroups'),
            'certificates' => $this->certificateOptions(),
            'businessTimezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'hasUnlockCapableNode' => VpsUnlock::hasCapableOnlineNode($node->vps),
            'unlockReporterName' => $unlockReporterName,
        ]);
    }

    public function update(SaveNodeRequest $request, Node $node): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $node): void {
                if (array_key_exists('outbound_rules', $request->validated())) {
                    app(OutboundRuleSets::class)->lock();
                }
                // Acquire SQLite's writer lock before reading the node and group status.
                DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
                $node->refresh();
                $data = $this->nodeData($request, $node);
                app(OutboundRuleSets::class)->validateReferences($data['outbound_rules'] ?? []);
                if ($node->getRawOriginal('protocol') !== $request->validated('protocol')) {
                    throw ValidationException::withMessages(['protocol' => '已有节点不能更换协议，请新建节点。']);
                }
                $before = $this->snapshot($node);
                $ids = array_key_exists('access_group_ids', $request->validated())
                    ? app(AccessGroupSelection::class)->validate($request->validated('access_group_ids') ?? [], $before['access_group_ids'])
                    : $before['access_group_ids'];
                $node->fill($data);
                if ($node->isDirty('port')) {
                    $this->assertPortAvailable($node->vps, $node->protocol, (int) $node->port, $node->id);
                }

                if ($node->isDirty() || $ids !== $before['access_group_ids']) {
                    $node->save();
                    $node->accessGroups()->sync($ids);
                    $this->recordOperation($request->user(), $node, 'updated', $before);
                }
            }, 5);
        } catch (QueryException $exception) {
            $this->portConflict($exception);
        }

        return redirect()->route('nodes.edit', $node)->with('status', '节点配置已保存。');
    }

    public function updateStatus(UpdateNodeStatusRequest $request, Node $node): RedirectResponse
    {
        DB::transaction(function () use ($request, $node): void {
            // Lock the owning VPS before the node so this matches VpsController::updateStatus lock order.
            DB::table('vps')->where('id', $node->vps_id)->update(['id' => DB::raw('id')]);
            DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
            $node->refresh();
            $targetActive = $request->boolean('is_active');
            if ($targetActive && ! $node->vps()->value('is_active')) {
                throw ValidationException::withMessages(['is_active' => '所属 VPS 已停用，请先启用该 VPS 后再启用节点。']);
            }
            $before = $this->snapshot($node);
            $node->is_active = $targetActive;

            if ($node->isDirty()) {
                $node->save();
                $this->recordOperation($request->user(), $node, $node->is_active ? 'enabled' : 'disabled', $before);
            }
        }, 5);

        return redirect()->route('nodes.edit', $node)->with('status', $node->is_active ? '节点配置已启用。' : '节点配置已停用。');
    }

    public function updateApiKey(UpdateNodeApiKeyRequest $request, Node $node): RedirectResponse
    {
        DB::transaction(function () use ($request, $node): void {
            DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
            $node->refresh();
            if ($node->api_key_version !== (int) $request->validated('version')) {
                throw ValidationException::withMessages(['version' => '节点密钥已变更，请刷新页面后重新确认。']);
            }
            $before = $this->snapshot($node);
            $this->generateApiKey($node);
            $node->save();
            $this->recordOperation($request->user(), $node, $before['api_key_version'] ? 'api_key_rotated' : 'api_key_created', $before);
        }, 5);

        return redirect()->route('nodes.edit', $node)->with('status', '节点 API 密钥已更新，旧密钥立即停止通过面板鉴权。请重新下载配置并更新节点程序。');
    }

    public function deploy(Node $node): View
    {
        $url = $this->panelUrl();
        $protocol = NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol'));
        abort_unless($protocol, 409);

        return view('nodes.deploy', [
            'node' => $node->load('vps'),
            'panelUrl' => $url,
            'protocol' => $protocol,
            'configPath' => '/etc/nanmonee-node/nodes/'.$node->id.'.json',
            'statePath' => GoBootstrapConfig::dataDir($node),
            'unit' => 'nanmonee-node@'.$node->id.'.service',
        ]);
    }

    public function installScript(Node $node, NodeInstallScript $scripts): Response
    {
        abort_unless($node->api_key, 409);
        $script = $scripts->make($node, $this->panelUrl());

        return response($script, 200, [
            'Content-Type' => 'text/x-shellscript; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="node-'.$node->id.'-install.sh"',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadApiConfig(Node $node): JsonResponse
    {
        abort_unless($node->api_key, 409);
        $url = $this->panelUrl();

        // Read the raw column first: an unknown stored protocol must fail closed
        // with 409 instead of raising while the enum cast is resolved.
        $protocol = NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol'));
        abort_unless($protocol, 409);

        $config = app(GoBootstrapConfig::class)->make($node, $url);

        return response()->json($config, 200, ['Content-Disposition' => 'attachment; filename="node-'.$node->id.'-api.json"',
            'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'], JSON_UNESCAPED_SLASHES);
    }

    private function panelUrl(): string
    {
        $url = rtrim(config('app.url'), '/');
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST)
            && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_QUERY) && ! parse_url($url, PHP_URL_FRAGMENT), 409);

        return $url;
    }

    private function generateApiKey(Node $node): void
    {
        $key = bin2hex(random_bytes(32));
        $node->forceFill(['api_key' => $key, 'api_key_hash' => hash('sha256', $key),
            'api_key_version' => ($node->api_key_version ?? 0) + 1, 'api_key_rotated_at' => now()]);
    }

    private function certificateOptions(): Collection
    {
        return Certificate::query()->where('status', 'active')->where('expires_at', '>', now())
            ->whereNotNull('certificate_pem')->whereNotNull('private_key_pem')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'domains', 'expires_at']);
    }

    private function nodeData(SaveNodeRequest $request, ?Node $existingNode = null): array
    {
        $validated = $request->validated();
        $data = $request->safe()->only(['name', 'protocol', 'port', 'connect_address', 'connect_port', 'hysteria2_ports', 'hysteria2_up_mbps', 'hysteria2_down_mbps', 'server_name', 'handshake_address', 'handshake_port', 'certificate_id', 'tls_certificate_path', 'tls_private_key_path', 'traffic_multiplier', 'sort_order']);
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

    private function portConflict(QueryException $exception): never
    {
        $message = $exception->getMessage();
        if (! str_contains($message, 'nodes_vps_transport_port_unique') && ! str_contains($message, 'nodes.vps_id, nodes.transport, nodes.port')) {
            throw $exception;
        }
        $protocol = NodeProtocol::tryFrom((string) request()->input('protocol'));

        throw ValidationException::withMessages(['port' => $protocol
            ? $this->portConflictMessage($protocol)
            : '同一 VPS 的相同传输端口已被占用，请更换端口。']);
    }

    private function portConflictMessage(NodeProtocol $protocol): string
    {
        return '同一 VPS 的 '.strtoupper($protocol->transport()).' 端口已被其他节点占用（停用节点也保留端口），请更换端口。';
    }

    private function snapshot(Node $node): array
    {
        return $node->auditSnapshot();
    }

    private function recordOperation(User $actor, Node $node, string $action, ?array $before = null): void
    {
        NodeOperation::create([
            'node_id' => $node->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($node),
        ]);
    }
}
