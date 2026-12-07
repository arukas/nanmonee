<?php

namespace App\Http\Controllers;

use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\VpsUnlock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class VpsUnlockController extends Controller
{
    public function refresh(Request $request, Vps $vps): RedirectResponse
    {
        if (! VpsUnlock::hasCapableOnlineNode($vps)) {
            return redirect(route('vps.show', $vps).'#unlock')
                ->with('status', '该 VPS 尚无支持解锁检测的在线节点，请先将 Agent 升级至支持版本。');
        }

        $cooldown = (int) config('vps-unlock.manual_cooldown_seconds', 300);
        $queued = RateLimiter::attempt('vps-unlock:'.$vps->id.':'.$vps->public_address, 1, function () use ($request, $vps): void {
            DB::transaction(function () use ($request, $vps): void {
                $requestedAt = now();
                Vps::query()->whereKey($vps->id)->toBase()->update([
                    'unlock_check_requested_at' => $requestedAt,
                ]);
                VpsOperation::create([
                    'vps_id' => $vps->id,
                    'actor_id' => $request->user()->id,
                    'action' => 'unlock_check_requested',
                    'values_after' => [
                        'public_address' => $vps->public_address,
                        'unlock_check_requested_at' => $requestedAt->toIso8601String(),
                    ],
                ]);
            }, 5);
        }, $cooldown);

        return redirect(route('vps.show', $vps).'#unlock')->with('status', $queued
            ? '已下发解锁检测请求，在线节点将在约 1 分钟内执行并上报，稍后刷新页面查看结果。'
            : '刚提交过解锁检测，请在 5 分钟后重试。');
    }
}
