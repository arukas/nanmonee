<?php

namespace App\Http\Controllers;

use App\Models\Vps;
use App\Services\VpsNetworkLookup;
use App\Services\VpsNetworkManagement;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class VpsNetworkController extends Controller
{
    public function refresh(Vps $vps, VpsNetworkManagement $network): RedirectResponse
    {
        $queued = $network->refresh($vps);

        return redirect(route('vps.show', $vps).'#network')->with('status', $queued
            ? '已提交公开网络查询，稍后刷新页面查看结果。'
            : '刚提交过查询，请在 5 分钟后重试。');
    }

    public function download(Request $request, Vps $vps, VpsNetworkManagement $network): Response
    {
        $script = $network->issueProbe($request->user(), $vps);

        return response($script, 200, [
            'Content-Type' => 'text/x-python; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="vps-'.$vps->id.'-network-probe.py"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function report(Request $request, Vps $vps): Response
    {
        $token = $request->bearerToken();
        $hash = $vps->network_probe_token_hash;
        abort_unless(is_string($hash) && is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            && hash_equals($hash, hash('sha256', $token)), 401);
        abort_unless($request->isJson() && strlen($request->getContent()) <= 24000, 422);

        $publicIp = function (string $attribute, mixed $value, Closure $fail): void {
            if (! VpsNetworkLookup::publicIp($value)) {
                $fail('A public IPv4 address is required.');
            }
        };
        $measurement = $request->validate([
            'sampled_at' => ['required', 'integer:strict', 'min:'.now()->subMinutes(15)->timestamp, 'max:'.now()->addMinute()->timestamp],
            'egress_ip' => ['present', 'nullable', 'ipv4', $publicIp],
            'carriers' => ['required', 'array:ct,cu,cm', 'required_array_keys:ct,cu,cm'],
            'carriers.*' => 'required|array:target,rtt_ms,loss,hops',
            'carriers.ct.target' => 'required|in:'.config('vps-network.carriers.ct.ip'),
            'carriers.cu.target' => 'required|in:'.config('vps-network.carriers.cu.ip'),
            'carriers.cm.target' => 'required|in:'.config('vps-network.carriers.cm.ip'),
            'carriers.*.rtt_ms' => 'present|nullable|numeric:strict|between:0,60000',
            'carriers.*.loss' => 'present|nullable|numeric:strict|between:0,100',
            'carriers.*.hops' => 'present|array|list|max:24',
            'carriers.*.hops.*' => 'required|array:ttl,ip,asns,rtt_ms',
            'carriers.*.hops.*.ttl' => 'required|integer:strict|between:1,24',
            'carriers.*.hops.*.ip' => ['required', 'ipv4', $publicIp],
            'carriers.*.hops.*.asns' => 'present|array|list|max:4',
            'carriers.*.hops.*.asns.*' => 'required|integer:strict|between:1,4294967294',
            'carriers.*.hops.*.rtt_ms' => 'required|numeric:strict|between:0,60000',
        ]);
        $at = gmdate('Y-m-d H:i:s', $measurement['sampled_at']);

        Vps::query()->whereKey($vps->id)->where('network_probe_token_hash', $hash)
            ->where(fn ($query) => $query->whereNull('network_measured_at')->orWhere('network_measured_at', '<', $at))
            ->toBase()->update([
                'network_measured_at' => $at,
                'network_measurement' => json_encode($measurement, JSON_THROW_ON_ERROR),
            ]);

        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
