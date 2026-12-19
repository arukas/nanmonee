<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveVpsRequest;
use App\Http\Requests\UpdateVpsStatusRequest;
use App\Models\Vps;
use App\Services\VpsManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VpsController extends Controller
{
    public function index(Request $request, VpsManagement $management): View
    {
        $rawStatus = $request->query('status');
        $status = is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive', 'all'], true) ? $rawStatus : 'active';

        return view('vps.index', [
            'vps' => $management->listing($status)->paginate(15)->withQueryString(),
            'selectedStatus' => $status,
        ]);
    }

    public function create(): View
    {
        return view('vps.form', ['vps' => new Vps()]);
    }

    public function store(SaveVpsRequest $request, VpsManagement $management): RedirectResponse
    {
        $vps = $management->create($request->user(), $request->validated());

        return redirect()->route('vps.show', $vps)->with('status', 'VPS 已创建，可以在详情页添加节点。');
    }

    public function show(Vps $vps, VpsManagement $management): View
    {
        return view('vps.show', $management->details($vps));
    }

    public function edit(Vps $vps): View
    {
        return view('vps.form', [
            'vps' => $vps,
            'inheritedCount' => $vps->nodes()->whereNull('connect_address')->count(),
            'activeNodesCount' => $vps->nodes()->where('is_active', true)->count(),
        ]);
    }

    public function update(SaveVpsRequest $request, Vps $vps, VpsManagement $management): RedirectResponse
    {
        $inherited = $management->update($request->user(), $vps, $request->validated());

        return redirect()->route('vps.show', $vps)->with('status', $inherited > 0
            ? "VPS 已保存；公网地址变更影响 {$inherited} 个继承地址的节点，客户端需更新订阅。"
            : 'VPS 已保存。');
    }

    public function syncObservedAddress(Request $request, Vps $vps, VpsManagement $management): RedirectResponse
    {
        ['applied_ip' => $appliedIp, 'inherited_count' => $inherited] = $management->applyObservedIp($request->user(), $vps);
        if ($appliedIp === null) {
            return redirect()->route('vps.show', $vps)->with('status', '当前没有可应用的同协议族观测 IP。');
        }

        return redirect()->route('vps.show', $vps)->with('status', $inherited > 0
            ? "公网地址已同步为 {$appliedIp}；影响 {$inherited} 个继承地址的节点，客户端需更新订阅。"
            : "公网地址已同步为 {$appliedIp}。");
    }

    public function updateStatus(UpdateVpsStatusRequest $request, Vps $vps, VpsManagement $management): RedirectResponse
    {
        ['disabled_nodes' => $disabledNodes, 'total_nodes' => $totalNodes] = $management->setActive($request->user(), $vps, $request->boolean('is_active'));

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
}
