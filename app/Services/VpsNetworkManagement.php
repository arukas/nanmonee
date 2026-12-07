<?php

namespace App\Services;

use App\Jobs\RefreshVpsNetwork;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class VpsNetworkManagement
{
    public function refresh(Vps $vps): bool
    {
        return RateLimiter::attempt($this->rateKey($vps), 1, function () use ($vps): void {
            RefreshVpsNetwork::dispatch($vps->id, $vps->public_address)->afterCommit();
        }, 300);
    }

    public function retryAfter(Vps $vps): int
    {
        return RateLimiter::availableIn($this->rateKey($vps));
    }

    private function rateKey(Vps $vps): string
    {
        return 'vps-network:'.$vps->id.':'.$vps->public_address;
    }

    public function issueProbe(User $actor, Vps $vps): string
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

        DB::transaction(function () use ($actor, $vps, $token): void {
            $changed = Vps::query()->whereKey($vps->id)->where('public_address', $vps->public_address)
                ->toBase()->update(['network_probe_token_hash' => hash('sha256', $token)]);
            abort_unless($changed === 1, 409);
            VpsOperation::create([
                'vps_id' => $vps->id, 'actor_id' => $actor->id, 'action' => 'probe_issued',
                'values_after' => ['public_address' => $vps->public_address],
            ]);
        }, 5);

        return $script;
    }
}
