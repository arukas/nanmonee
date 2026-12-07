<?php

namespace App\Http\Controllers;

use App\Jobs\RefreshVpsNetwork;
use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\VpsNetworkLookup;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class VpsNetworkController extends Controller
{
    public function refresh(Vps $vps): RedirectResponse
    {
        $queued = RateLimiter::attempt('vps-network:'.$vps->id.':'.$vps->public_address, 1, function () use ($vps): void {
            RefreshVpsNetwork::dispatch($vps->id, $vps->public_address);
        }, 300);

        return redirect(route('vps.show', $vps).'#network')->with('status', $queued
            ? '已提交公开网络查询，稍后刷新页面查看结果。'
            : '刚提交过查询，请在 5 分钟后重试。');
    }

    public function download(Request $request, Vps $vps): Response
    {
        $url = rtrim(config('app.url'), '/').route('vps.network.report', $vps, absolute: false);
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https', 409, '探针上报需要 HTTPS 站点地址。');

        $token = bin2hex(random_bytes(32));
        $config = base64_encode(json_encode([
            'vps_id' => $vps->id,
            'url' => $url,
            'token' => $token,
            'targets' => array_map(fn (array $carrier) => $carrier['ip'], config('vps-network.carriers')),
        ], JSON_THROW_ON_ERROR));
        $source = file_get_contents(resource_path('deploy/vps-network-probe.py'));
        $script = str_replace('__NANMONEE_PROBE_CONFIG__', $config, $source, $replacements);
        abort_unless($replacements === 1, 500);

        DB::transaction(function () use ($request, $vps, $token): void {
            $changed = Vps::query()->whereKey($vps->id)->where('public_address', $vps->public_address)
                ->toBase()->update(['network_probe_token_hash' => hash('sha256', $token)]);
            abort_unless($changed === 1, 409);
            VpsOperation::create([
                'vps_id' => $vps->id, 'actor_id' => $request->user()->id, 'action' => 'probe_issued',
                'values_after' => ['public_address' => $vps->public_address],
            ]);
        }, 5);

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
