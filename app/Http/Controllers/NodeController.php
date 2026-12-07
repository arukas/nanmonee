<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveNodeRequest;
use App\Http\Requests\UpdateNodeApiKeyRequest;
use App\Http\Requests\UpdateNodeStatusRequest;
use App\Models\Node;
use App\Models\SiteResetSetting;
use App\Models\Vps;
use App\Services\NodeDeployment;
use App\Services\NodeManagement;
use App\Services\VpsUnlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class NodeController extends Controller
{
    public function __construct(private NodeManagement $nodes, private NodeDeployment $deployment)
    {
    }

    public function index(Request $request): View
    {
        $vpsId = filter_var($request->query('vps_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $rawStatus = $request->query('status');
        $status = is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive', 'all'], true) ? $rawStatus : 'active';

        return view('nodes.index', [
            'nodes' => $this->nodes->listing($vpsId, $status)->paginate(15)->withQueryString(),
            'vpsList' => Vps::orderBy('name')->orderBy('id')->get(),
            'selectedVps' => $vpsId,
            'selectedStatus' => $status,
        ]);
    }

    public function create(): View
    {
        return view('nodes.create', ['vpsList' => $this->nodes->availableHosts()->get()]);
    }

    public function createForVps(Vps $vps): View|RedirectResponse
    {
        if (! $vps->is_active) {
            return redirect()->route('vps.show', $vps)->withErrors(['vps' => '该 VPS 已停用，请先启用后再新建节点。']);
        }

        return view('nodes.form', [
            'node' => new Node(),
            'vps' => $vps,
            'accessGroups' => $this->nodes->accessGroupOptions(),
            'certificates' => $this->nodes->certificateOptions(),
        ]);
    }

    public function store(SaveNodeRequest $request, Vps $vps): RedirectResponse
    {
        $node = $this->nodes->create($request->user(), $vps, $request->validated());

        return redirect()->route('nodes.edit', $node)->with('status', '节点配置已创建，默认为停用。');
    }

    public function edit(Node $node): View
    {
        $node->load(['vps.nodes', 'accessGroups']);
        $accessGroups = $this->nodes->accessGroupOptions($node->accessGroups->modelKeys());
        $reporterId = $node->vps->unlock_snapshot['reported_by_node_id'] ?? null;
        $unlockReporterName = is_int($reporterId)
            ? ($node->vps->nodes->firstWhere('id', $reporterId)?->name ?? '#'.$reporterId)
            : null;

        return view('nodes.form', [
            ...compact('node', 'accessGroups'),
            'certificates' => $this->nodes->certificateOptions(),
            'businessTimezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'hasUnlockCapableNode' => VpsUnlock::hasCapableOnlineNode($node->vps),
            'unlockReporterName' => $unlockReporterName,
        ]);
    }

    public function update(SaveNodeRequest $request, Node $node): RedirectResponse
    {
        $this->nodes->update($request->user(), $node, $request->validated());

        return redirect()->route('nodes.edit', $node)->with('status', '节点配置已保存。');
    }

    public function updateStatus(UpdateNodeStatusRequest $request, Node $node): RedirectResponse
    {
        $this->nodes->setActive($request->user(), $node, $request->boolean('is_active'));

        return redirect()->route('nodes.edit', $node)->with('status', $node->is_active ? '节点配置已启用。' : '节点配置已停用。');
    }

    public function updateApiKey(UpdateNodeApiKeyRequest $request, Node $node): RedirectResponse
    {
        $this->nodes->rotateKey($request->user(), $node, (int) $request->validated('version'));

        return redirect()->route('nodes.edit', $node)->with('status', '节点 API 密钥已更新，旧密钥立即停止通过面板鉴权。请重新下载配置并更新节点程序。');
    }

    public function deploy(Node $node): View
    {
        return view('nodes.deploy', ['node' => $node->load('vps'), ...$this->deployment->details($node)]);
    }

    public function installScript(Node $node): Response
    {
        return response($this->deployment->script($node), 200, [
            'Content-Type' => 'text/x-shellscript; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="node-'.$node->id.'-install.sh"',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadApiConfig(Node $node): JsonResponse
    {
        return response()->json($this->deployment->config($node), 200, ['Content-Disposition' => 'attachment; filename="node-'.$node->id.'-api.json"',
            'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'], JSON_UNESCAPED_SLASHES);
    }
}
