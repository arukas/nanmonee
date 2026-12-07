<?php

namespace App\Http\Controllers;

use App\Enums\ProbeType;
use App\Models\Node;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Probe target管理: the addresses every active node measures latency against.
 *
 * One page, inline create and edit: the list is short by design, so a separate
 * form page would be more navigation than content.
 */
class ProbeTargetController extends Controller
{
    public function index(): View
    {
        $targets = ProbeTarget::query()->orderBy('sort_order')->orderBy('id')->get();
        $nodes = Node::query()->with('vps')->where('is_active', true)->orderBy('id')->get();

        // Latest sample per (target, node), shaped for a compact matrix.
        $results = ProbeResult::query()
            ->whereIn('probe_target_id', $targets->modelKeys())
            ->whereIn('node_id', $nodes->modelKeys())
            ->get()
            ->groupBy('probe_target_id');

        return view('probes.index', compact('targets', 'nodes', 'results'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $target = ProbeTarget::create($data);

        return redirect()->route('probes.index')->with('status', '探针地址已添加：'.$target->name.'。');
    }

    public function update(Request $request, ProbeTarget $probeTarget): RedirectResponse
    {
        $data = $this->validated($request, $probeTarget);
        $probeTarget->update($data);

        return redirect()->route('probes.index')->with('status', '探针地址已更新。');
    }

    public function destroy(ProbeTarget $probeTarget): RedirectResponse
    {
        $name = $probeTarget->name;
        // Results cascade with the target, so the matrix cannot keep stale cells.
        DB::transaction(fn () => $probeTarget->delete(), 5);

        return redirect()->route('probes.index')->with('status', '已移除探针地址：'.$name.'。');
    }

    /**
     * @return array{name: string, type: ProbeType, target: string, interval_seconds: int, timeout_ms: int, sort_order: int, is_active: bool}
     */
    private function validated(Request $request, ?ProbeTarget $target = null): array
    {
        $request->merge([
            'type' => ProbeType::tryFrom((string) $request->input('type'))?->value ?? $request->input('type'),
            'interval_seconds' => (int) $request->input('interval_seconds', 60),
            'timeout_ms' => (int) $request->input('timeout_ms', 3000),
            'sort_order' => (int) $request->input('sort_order', 0),
            'is_active' => $request->boolean('is_active'),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'type' => ['required', Rule::enum(ProbeType::class)],
            'target' => ['required', 'string', 'max:255'],
            'interval_seconds' => ['required', 'integer:strict', 'between:10,3600'],
            'timeout_ms' => ['required', 'integer:strict', 'between:500,10000'],
            'sort_order' => ['required', 'integer:strict', 'between:0,65535'],
            'is_active' => ['required', 'boolean'],
        ]);

        $type = ProbeType::from($data['type']);
        $value = trim($data['target']);

        // ICMP takes a bare host. Everything else may carry an explicit port,
        // otherwise the type's default port applies at probe time.
        if ($type === ProbeType::Icmp) {
            abort_if(str_contains($value, ':'), 422, 'ICMP 目标只填主机或地址，不带端口。');
            abort_unless(preg_match(ProbeTarget::HOST_PATTERN, $value) === 1 || filter_var($value, FILTER_VALIDATE_IP) !== false, 422, '目标地址格式不正确。');
        } else {
            $parts = explode(':', $value, 2);
            abort_unless(preg_match(ProbeTarget::HOST_PATTERN, $parts[0]) === 1 || filter_var($parts[0], FILTER_VALIDATE_IP) !== false, 422, '目标主机格式不正确。');
            if (isset($parts[1])) {
                abort_unless(preg_match('/\A(?:[1-9][0-9]{0,4})\z/', $parts[1]) === 1 && (int) $parts[1] <= 65535, 422, '端口必须介于 1 和 65535。');
            }
        }

        $value = strtolower($value);

        // The unique index covers (type, target); surface it as a validation
        // error instead of a database exception.
        $duplicate = ProbeTarget::query()
            ->where('type', $type)->where('target', $value)
            ->when($target !== null, fn ($query) => $query->whereKeyNot($target->id))
            ->exists();
        abort_if($duplicate, 422, '同样的目标与协议已存在。');

        return [
            'name' => $data['name'],
            'type' => $type,
            'target' => $value,
            'interval_seconds' => $data['interval_seconds'],
            'timeout_ms' => $data['timeout_ms'],
            'sort_order' => $data['sort_order'],
            'is_active' => $data['is_active'],
        ];
    }
}
