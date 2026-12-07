<?php

namespace App\Http\Controllers;

use App\Models\Vps;
use App\Services\VpsUnlock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VpsUnlockController extends Controller
{
    public function refresh(Request $request, Vps $vps): RedirectResponse
    {
        $result = VpsUnlock::requestRefresh($request->user(), $vps);

        return redirect(route('vps.show', $vps).'#unlock')->with('status', match ($result['status']) {
            'queued' => '已下发解锁检测请求，在线节点将在约 1 分钟内执行并上报，稍后刷新页面查看结果。',
            'not_ready' => '该 VPS 尚无支持解锁检测的在线节点，请先将 Agent 升级至支持版本。',
            default => '刚提交过解锁检测，请在 5 分钟后重试。',
        });
    }
}
