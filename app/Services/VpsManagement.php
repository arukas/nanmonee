<?php

namespace App\Services;

use App\Jobs\RefreshVpsNetwork;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VpsManagement
{
    public function listing(string $status): Builder
    {
        return Vps::query()
        ->when($status === 'active', fn ($query) => $query->where('is_active', true))
        ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
        ->withCount(['nodes'])
        ->withCount(['nodes as communicating_nodes_count' => fn ($query) => $query
            ->where('last_seen_at', '>=', now()->subSeconds(Node::COMMUNICATION_TIMEOUT_SECONDS))])
        ->orderByDesc('id');
    }

    public function create(User $actor, array $data): Vps
    {
        try {
            return DB::transaction(function () use ($actor, $data): Vps {
                $vps = new Vps($data);
                $vps->is_active = true;
                $vps->save();
                $this->recordOperation($actor, $vps, 'created', null);

                return $vps;
            }, 5);
        } catch (QueryException $exception) {
            throw $this->addressConflict($exception);
        }
    }

    public function details(Vps $vps): array
    {
        $vps->load([
            'nodeRelease',
            'nodes' => fn ($query) => $query->with(['accessGroups', 'systemStatus'])->orderBy('sort_order')->orderBy('id'),
        ]);

        // Node-measured latency to the managed probe targets, newest sample per
        // target and node. Empty when no target or node exists yet.
        $nodes = $vps->nodes;
        $targets = ProbeTarget::query()->active()->orderBy('sort_order')->orderBy('id')->get();
        $probeResults = $nodes->isEmpty() || $targets->isEmpty() ? collect() : ProbeResult::query()
            ->whereIn('node_id', $nodes->modelKeys())
            ->whereIn('probe_target_id', $targets->modelKeys())
            ->get()
            ->groupBy('probe_target_id');

        $reporterId = $vps->unlock_snapshot['reported_by_node_id'] ?? null;
        $unlockReporterName = is_int($reporterId)
            ? ($nodes->firstWhere('id', $reporterId)?->name ?? '#'.$reporterId)
            : null;

        $observedIpConflict = $vps->canApplyObservedIp()
            ? Vps::query()->where('public_address', $vps->observed_ip)->whereKeyNot($vps->id)->first(['id', 'name'])
            : null;

        return [
            'vps' => $vps,
            'inheritedCount' => $vps->nodes->whereNull('connect_address')->count(),
            'activeNodesCount' => $vps->nodes->where('is_active', true)->count(),
            'probeTargets' => $targets,
            'probeResults' => $probeResults,
            'businessTimezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'hasUnlockCapableNode' => VpsUnlock::hasCapableOnlineNode($vps),
            'unlockReporterName' => $unlockReporterName,
            'observedIpConflict' => $observedIpConflict,
        ];
    }

    public function update(User $actor, Vps $vps, array $data): int
    {
        $inherited = 0;
        try {
            DB::transaction(function () use ($actor, $data, $vps, &$inherited): void {
                // Acquire SQLite's writer lock before reading the current row.
                DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
                $vps->refresh();
                $before = self::snapshot($vps);
                $vps->fill($data);
                if (! $vps->isDirty()) {
                    return;
                }
                $addressChanged = $vps->isDirty('public_address');
                if ($addressChanged) {
                    $vps->forceFill([
                        'network_snapshot' => null,
                        'network_measurement' => null,
                        'network_measured_at' => null,
                        'network_probe_token_hash' => null,
                        'unlock_snapshot' => null,
                        'unlock_checked_at' => null,
                        'unlock_check_requested_at' => null,
                        'observed_ip' => null,
                        'observed_ip_since' => null,
                        'observed_ip_at' => null,
                    ]);
                }
                $vps->save();
                // Only inherited nodes change effective address; overrides stay put.
                $inherited = $addressChanged ? $vps->nodes()->whereNull('connect_address')->count() : 0;
                $this->recordOperation($actor, $vps, 'updated', $before);
            }, 5);
        } catch (QueryException $exception) {
            throw $this->addressConflict($exception);
        }

        return $inherited;
    }

    /**
     * Manually applies the currently observed agent public IP to the VPS
     * record, skipping the automatic confirmation wait when an operator confirms
     * the change right away.
     *
     * @return array{applied_ip: string|null, inherited_count: int}
     */
    public function applyObservedIp(User $actor, Vps $vps): array
    {
        $inherited = 0;
        $appliedIp = null;

        try {
            DB::transaction(function () use ($actor, $vps, &$inherited, &$appliedIp): void {
                DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
                $vps->refresh();
                if (! $vps->canApplyObservedIp() || ! VpsNetworkLookup::publicIp($vps->observed_ip)) {
                    return;
                }

                $targetIp = $vps->observed_ip;
                if (Vps::query()->where('public_address', $targetIp)->whereKeyNot($vps->id)->exists()) {
                    throw ValidationException::withMessages(['public_address' => '该公网地址已被其他 VPS 使用。']);
                }

                $before = self::snapshot($vps);
                $hadNetworkSnapshot = $vps->network_snapshot !== null;
                $unlockMatchesNewIp = ($vps->unlock_snapshot['egress_ipv4'] ?? null) === $targetIp
                    || ($vps->unlock_snapshot['egress_ipv6'] ?? null) === $targetIp;

                $updates = [
                    'public_address' => $targetIp,
                    'network_snapshot' => null,
                    'network_measurement' => null,
                    'network_measured_at' => null,
                ];
                if (! $unlockMatchesNewIp) {
                    $updates['unlock_snapshot'] = null;
                    $updates['unlock_checked_at'] = null;
                    $updates['unlock_check_requested_at'] = null;
                }

                $vps->forceFill($updates)->save();
                $inherited = $vps->nodes()->whereNull('connect_address')->count();
                $appliedIp = $targetIp;
                $this->recordOperation($actor, $vps, 'updated', $before);

                if ($hadNetworkSnapshot) {
                    RefreshVpsNetwork::dispatch($vps->id, $targetIp)->afterCommit();
                }
            }, 5);
        } catch (QueryException $exception) {
            throw $this->addressConflict($exception);
        }

        return ['applied_ip' => $appliedIp, 'inherited_count' => $inherited];
    }

    public function setActive(User $actor, Vps $vps, bool $targetActive): array
    {
        $disabledNodes = 0;
        $totalNodes = 0;

        DB::transaction(function () use ($actor, $targetActive, $vps, &$disabledNodes, &$totalNodes): void {
            // Lock the VPS row before its nodes so concurrent node enables cannot race a VPS disable.
            DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
            $vps->refresh();
            $before = self::snapshot($vps);
            $vps->is_active = $targetActive;

            if (! $targetActive) {
                DB::table('nodes')->where('vps_id', $vps->id)->where('is_active', true)->update(['id' => DB::raw('id')]);
                $activeNodes = $vps->nodes()->where('is_active', true)->orderBy('id')->get();
                foreach ($activeNodes as $node) {
                    $nodeBefore = $node->auditSnapshot();
                    $node->is_active = false;
                    $node->save();
                    NodeOperation::create([
                        'node_id' => $node->id,
                        'actor_id' => $actor->id,
                        'action' => 'disabled',
                        'values_before' => $nodeBefore,
                        'values_after' => $node->auditSnapshot(),
                    ]);
                    $disabledNodes++;
                }
            }

            if ($vps->isDirty()) {
                $vps->save();
                $this->recordOperation($actor, $vps, $vps->is_active ? 'enabled' : 'disabled', $before);
            }

            $totalNodes = $vps->nodes()->count();
        }, 5);

        return ['disabled_nodes' => $disabledNodes, 'total_nodes' => $totalNodes];
    }

    private function addressConflict(QueryException $exception): ValidationException
    {
        if (str_contains($exception->getMessage(), 'vps_public_address_unique') || str_contains($exception->getMessage(), 'vps.public_address')) {
            return ValidationException::withMessages(['public_address' => '该公网地址已被其他 VPS 使用。']);
        }

        return ValidationException::withMessages(['public_address' => 'VPS 保存失败，请刷新后重试。']);
    }

    public static function snapshot(Vps $vps): array
    {
        return $vps->only(['name', 'country_code', 'public_address', 'auto_sync_public_address', 'notes', 'is_active', ...array_keys(Vps::CARRIERS), 'ingress_mbps', 'egress_mbps']);
    }

    private function recordOperation(User $actor, Vps $vps, string $action, ?array $before): void
    {
        VpsOperation::create([
            'vps_id' => $vps->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => self::snapshot($vps),
        ]);
    }
}
