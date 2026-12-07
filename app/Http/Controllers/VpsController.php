<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveVpsRequest;
use App\Http\Requests\UpdateVpsStatusRequest;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\VpsUnlock;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VpsController extends Controller
{
    public function index(Request $request): View
    {
        $rawStatus = $request->query('status');
        $status = is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive', 'all'], true) ? $rawStatus : 'active';

        return view('vps.index', [
            'vps' => Vps::query()
                ->when($status === 'active', fn ($query) => $query->where('is_active', true))
                ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
                ->withCount(['nodes'])
                ->withCount(['nodes as communicating_nodes_count' => fn ($query) => $query
                    ->where('last_seen_at', '>=', now()->subSeconds(Node::COMMUNICATION_TIMEOUT_SECONDS))])
                ->orderByDesc('id')->paginate(15)->withQueryString(),
            'selectedStatus' => $status,
        ]);
    }

    public function create(): View
    {
        return view('vps.form', ['vps' => new Vps()]);
    }

    public function store(SaveVpsRequest $request): RedirectResponse
    {
        try {
            $vps = DB::transaction(function () use ($request): Vps {
                $vps = new Vps($request->safe()->only(['name', 'public_address', 'notes']));
                $vps->is_active = true;
                $vps->save();
                $this->recordOperation($request->user(), $vps, 'created', null);

                return $vps;
            }, 5);
        } catch (QueryException $exception) {
            throw $this->addressConflict($exception);
        }

        return redirect()->route('vps.show', $vps)->with('status', 'VPS 已创建，可以在详情页添加节点。');
    }

    public function show(Vps $vps): View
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

        return view('vps.show', [
            'vps' => $vps,
            'inheritedCount' => $vps->nodes->whereNull('connect_address')->count(),
            'activeNodesCount' => $vps->nodes->where('is_active', true)->count(),
            'probeTargets' => $targets,
            'probeResults' => $probeResults,
            'businessTimezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'hasUnlockCapableNode' => VpsUnlock::hasCapableOnlineNode($vps),
            'unlockReporterName' => $unlockReporterName,
        ]);
    }

    public function edit(Vps $vps): View
    {
        return view('vps.form', [
            'vps' => $vps,
            'inheritedCount' => $vps->nodes()->whereNull('connect_address')->count(),
            'activeNodesCount' => $vps->nodes()->where('is_active', true)->count(),
        ]);
    }

    public function update(SaveVpsRequest $request, Vps $vps): RedirectResponse
    {
        $inherited = 0;
        try {
            DB::transaction(function () use ($request, $vps, &$inherited): void {
                // Acquire SQLite's writer lock before reading the current row.
                DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
                $vps->refresh();
                $before = $this->snapshot($vps);
                $vps->fill($request->safe()->only(['name', 'public_address', 'notes']));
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
                    ]);
                }
                $vps->save();
                // Only inherited nodes change effective address; overrides stay put.
                $inherited = $addressChanged ? $vps->nodes()->whereNull('connect_address')->count() : 0;
                $this->recordOperation($request->user(), $vps, 'updated', $before);
            }, 5);
        } catch (QueryException $exception) {
            throw $this->addressConflict($exception);
        }

        return redirect()->route('vps.show', $vps)->with('status', $inherited > 0
            ? "VPS 已保存；公网地址变更影响 {$inherited} 个继承地址的节点，客户端需更新订阅。"
            : 'VPS 已保存。');
    }

    public function updateStatus(UpdateVpsStatusRequest $request, Vps $vps): RedirectResponse
    {
        $disabledNodes = 0;
        $totalNodes = 0;

        DB::transaction(function () use ($request, $vps, &$disabledNodes, &$totalNodes): void {
            // Lock the VPS row before its nodes so concurrent node enables cannot race a VPS disable.
            DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
            $vps->refresh();
            $targetActive = $request->boolean('is_active');
            $before = $this->snapshot($vps);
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
                        'actor_id' => $request->user()->id,
                        'action' => 'disabled',
                        'values_before' => $nodeBefore,
                        'values_after' => $node->auditSnapshot(),
                    ]);
                    $disabledNodes++;
                }
            }

            if ($vps->isDirty()) {
                $vps->save();
                $this->recordOperation($request->user(), $vps, $vps->is_active ? 'enabled' : 'disabled', $before);
            }

            $totalNodes = $vps->nodes()->count();
        }, 5);

        if (! $vps->is_active) {
            $message = $disabledNodes > 0
                ? "VPS 已停用，并已停用其下 {$disabledNodes} 个节点。"
                : 'VPS 已停用。';
        } else {
            $message = $totalNodes > 0
                ? 'VPS 已启用，所属节点保持停用状态，请按需手动启用。'
                : 'VPS 已启用。';
        }

        return redirect()->route('vps.show', $vps)->with('status', $message);
    }

    private function addressConflict(QueryException $exception): ValidationException
    {
        if (str_contains($exception->getMessage(), 'vps_public_address_unique') || str_contains($exception->getMessage(), 'vps.public_address')) {
            return ValidationException::withMessages(['public_address' => '该公网地址已被其他 VPS 使用。']);
        }

        return ValidationException::withMessages(['public_address' => 'VPS 保存失败，请刷新后重试。']);
    }

    private function snapshot(Vps $vps): array
    {
        return $vps->only(['name', 'public_address', 'notes', 'is_active']);
    }

    private function recordOperation(User $actor, Vps $vps, string $action, ?array $before): void
    {
        VpsOperation::create([
            'vps_id' => $vps->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($vps),
        ]);
    }
}
