<?php

namespace App\Http\Controllers;

use App\Models\NodeRelease;
use App\Models\Vps;
use App\Services\NodeReleaseManagement;
use App\Services\VpsUpgradeManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Panel-driven agent upgrades for one VPS.
 *
 * The panel only records intent: it stores a target release on the VPS and lets
 * the host's root updater act on it. Nothing here reaches the host, and no
 * privileged operation can be triggered from the node API.
 */
class VpsUpgradeController extends Controller
{
    public function releases(NodeReleaseManagement $management): View
    {
        $releases = $management->listing()->get();

        return view('releases.index', [
            'releases' => $releases,
            'usage' => $releases->keyBy('id'),
        ]);
    }

    public function syncReleases(NodeReleaseManagement $management): RedirectResponse
    {
        try {
            $result = $management->sync();
        } catch (\RuntimeException $exception) {
            return redirect()->route('releases.index')->withErrors(['github_sync' => $exception->getMessage()]);
        }

        if ($result === false) {
            return redirect()->route('releases.index')->withErrors(['github_sync' => '刚完成过 GitHub 同步，请一分钟后再试。']);
        }

        return redirect()->route('releases.index')
            ->with('status', sprintf(
                'GitHub 同步完成：新增 %d，已存在 %d，跳过 %d。',
                count($result['imported']),
                count($result['existing']),
                count($result['skipped']),
            ))
            ->with('release_sync_skipped', $result['skipped']);
    }

    public function storeRelease(Request $request, NodeReleaseManagement $management): RedirectResponse
    {
        $release = $management->save(new NodeRelease(), $request->all());

        return redirect()->route('releases.index')->with('status', '已登记版本 '.$release->version.'。');
    }

    public function updateRelease(Request $request, NodeRelease $nodeRelease, NodeReleaseManagement $management): RedirectResponse
    {
        $management->save($nodeRelease, $request->all());

        return redirect()->route('releases.index')->with('status', '版本 '.$nodeRelease->version.' 已更新。');
    }

    public function retire(NodeRelease $nodeRelease, NodeReleaseManagement $management): RedirectResponse
    {
        $management->retire($nodeRelease);

        return redirect()->route('releases.index')->with('status', '版本 '.$nodeRelease->version.' 已停用，不能再指定为新目标。');
    }

    public function request(Request $request, Vps $vps, VpsUpgradeManagement $management): RedirectResponse
    {
        $id = $management->request($request->user(), $vps, $request->input('node_release_id'));

        return redirect(route('vps.show', $vps).'#upgrade')->with('status', $id !== false
            ? '已登记升级目标；VPS 上的定时器会在几分钟内执行并回传结果。'
            : '刚提交过升级请求，请等待一分钟后再试。');
    }

    public function cancel(Request $request, Vps $vps, VpsUpgradeManagement $management): RedirectResponse
    {
        $input = $request->validate(['upgrade_request_id' => 'sometimes|required|uuid']);
        $id = isset($input['upgrade_request_id']) ? strtolower($input['upgrade_request_id']) : $vps->upgrade_request_id;
        $management->cancel($request->user(), $vps, $id);

        return redirect(route('vps.show', $vps).'#upgrade')->with('status', '已撤销尚未执行的升级请求。');
    }

    public function installScript(Request $request, Vps $vps, VpsUpgradeManagement $management): Response
    {
        return response($management->issueUpdater($request->user(), $vps), 200, [
            'Content-Type' => 'text/x-shellscript; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="vps-'.$vps->id.'-updater-install.sh"',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
