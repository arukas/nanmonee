<?php

namespace Tests\Feature;

use App\Jobs\RefreshVpsNetwork;
use App\Models\User;
use App\Models\VpsOperation;
use App\Services\VpsNetworkLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VpsNetworkTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_checks_show_the_observed_network_and_keep_dated_results_on_provider_failure(): void
    {
        $this->freezeTime();
        $ip = '8.8.8.8';
        $vps = $this->makeVps(['public_address' => $ip]);
        $failed = false;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$failed, $ip) {
            if ($failed) {
                return Http::response(null, 429);
            }

            return match (strtok($request->url(), '?')) {
                'https://api.globalping.io/v1/measurements' => Http::response(['id' => 'probe123'], 202),
                'https://stat.ripe.net/data/network-info/data.json' => Http::response([
                    'data' => ['asns' => ['36352'], 'prefix' => '8.8.8.0/24'],
                ]),
                'https://api.ipquery.io/'.$ip => Http::response([
                    'ip' => $ip, 'isp' => ['org' => '<script>VPS</script>'], 'location' => ['country_code' => 'us'],
                    'risk' => ['risk_score' => 0, 'is_datacenter' => true, 'assessment' => ['level' => 'none', 'coverage' => 'fresh']],
                ]),
                'https://stat.ripe.net/data/looking-glass/data.json' => Http::response([
                    'data' => ['rrcs' => [['peers' => [
                        ['as_path' => '3356 174 36352 36352', 'prefix' => '8.8.8.0/24'],
                        ['as_path' => '1299 36352', 'prefix' => '1.1.1.0/24'],
                        ['as_path' => '2914 15169', 'prefix' => '8.8.8.0/24'],
                    ]]]],
                ]),
                'https://api.globalping.io/v1/measurements/probe123' => Http::response([
                    'status' => 'finished', 'target' => $ip,
                    'results' => [
                        $this->point('JP', 'Tokyo', $ip, ['avg' => 110.25, 'rcv' => 3, 'loss' => 0]),
                        $this->point('HK', 'Hong Kong', $ip, ['avg' => 0, 'rcv' => 0, 'loss' => 100]),
                        $this->point('AU', 'Melbourne', $ip, ['avg' => 3, 'rcv' => 3, 'loss' => 0]),
                    ],
                ]),
                default => $this->fail('Unexpected HTTP request: '.$request->url()),
            };
        });

        $job = new RefreshVpsNetwork($vps->id, $ip);
        $lookup = app(VpsNetworkLookup::class);
        $job->handle($lookup);
        $snapshot = $vps->fresh()->network_snapshot;
        $this->assertSame('US', $snapshot['profile']['data']['country_code']);
        $this->assertSame([36352], $snapshot['asn']['data']['asns']);
        $this->assertSame([174, 3356], array_column($snapshot['tier1']['data'], 'asn'));
        $this->assertSame([true, false], array_column($snapshot['tier1']['data'], 'adjacent'));
        $this->assertSame([3356, 174, 36352], $snapshot['tier1']['data'][0]['path']);
        $this->assertSame(110.25, $snapshot['latency']['data']['points']['JP']['rtt_ms']);
        $this->assertNull($snapshot['latency']['data']['points']['HK']['rtt_ms']);
        $this->assertArrayNotHasKey('AU', $snapshot['latency']['data']['points']);
        $this->assertSame($vps->updated_at->timestamp, $vps->fresh()->updated_at->timestamp);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['target'] === $ip && $request['measurementOptions']['packets'] === 3);

        $this->signIn(User::factory()->admin()->create());
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('AS36352')->assertSee('110.3 ms')
            ->assertSee('无回应')->assertSee('无可用探针')->assertSee('未命中 · 0/100')
            ->assertSee('<script>VPS</script>')->assertDontSee('<script>VPS</script>', false);

        $failed = true;
        $this->travel(6)->hours();
        $job->handle($lookup);
        $stale = $vps->fresh()->network_snapshot;
        $this->assertFalse($stale['profile']['ok']);
        $this->assertSame($snapshot['profile']['data'], $stale['profile']['data']);
        $this->assertSame($snapshot['profile']['at'], $stale['profile']['at']);
        $this->assertGreaterThan($snapshot['checked_at'], $stale['checked_at']);
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('IPQuery 本次未取得数据');
    }

    #[DataProvider('nonPublicIps')]
    public function test_no_provider_is_contacted_for_a_non_public_address(string $ip): void
    {
        Http::fake();
        $lookup = app(VpsNetworkLookup::class);
        $this->assertNull($lookup->check($ip, null)['ip']);
        Http::assertNothingSent();
    }

    public static function nonPublicIps(): array
    {
        return [['127.0.0.1'], ['100.64.1.1'], ['192.0.2.1'], ['224.0.0.1'], ['fd00::1'], ['::ffff:8.8.8.8']];
    }

    public function test_members_cannot_read_network_data_refresh_or_download_a_probe(): void
    {
        Queue::fake();
        $vps = $this->makeVps();
        $this->signIn(User::factory()->create());
        $this->get(route('vps.show', $vps))->assertForbidden();
        $this->post(route('vps.network.refresh', $vps))->assertForbidden();
        $this->post(route('vps.network.download', $vps))->assertForbidden();
        Queue::assertNothingPushed();
        $this->assertNull($vps->fresh()->network_probe_token_hash);
    }

    public function test_manual_refresh_is_rate_limited_and_the_schedule_checks_opted_in_vps_only(): void
    {
        Queue::fake();
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => '8.8.8.8', 'network_snapshot' => ['ip' => null]]);
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('vps.network.refresh', $vps))->assertRedirect(route('vps.show', $vps).'#network');
        $this->post(route('vps.network.refresh', $vps))->assertSessionHas('status', '刚提交过查询，请在 5 分钟后重试。');
        Queue::assertPushed(RefreshVpsNetwork::class, 1);
        Queue::assertPushed(RefreshVpsNetwork::class, fn ($job) => $job->vpsId === $vps->id && $job->address === $vps->public_address);

        Queue::fake();
        $this->artisan('vps:refresh-network')->assertSuccessful();
        Queue::assertPushed(RefreshVpsNetwork::class, 1);
        Queue::assertPushed(RefreshVpsNetwork::class, fn ($job) => $job->vpsId === $other->id);
    }

    public function test_probe_is_scoped_and_revoked_on_reissue_or_address_change(): void
    {
        config(['app.url' => 'https://panel.example']);
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => '1.1.1.1']);
        $this->signIn(User::factory()->admin()->create());
        $download = $this->post(route('vps.network.download', $vps))->assertOk()->assertDownload('vps-'.$vps->id.'-network-probe.py');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $config = $this->probeConfig($download->getContent());
        $token = $config['token'];
        $this->assertSame('https://panel.example'.route('vps.network.report', $vps, absolute: false), $config['url']);
        $this->assertSame(hash('sha256', $token), $vps->fresh()->network_probe_token_hash);
        $this->assertArrayNotHasKey('network_probe_token_hash', $vps->fresh()->toArray());
        $this->assertSame(['public_address' => $vps->public_address], VpsOperation::sole()->values_after);
        $report = $this->measurement();
        $this->withToken($token)->postJson(route('vps.network.report', $other), $report)->assertUnauthorized();
        $this->postJson(route('vps.network.report', $vps), $report)->assertNoContent();
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('163 骨干 · AS4134')->assertSee('中国移动 · 上海')
            ->assertSee('207.6 ms')->assertDontSee($token);

        $replacement = $this->probeConfig($this->post(route('vps.network.download', $vps))->assertOk()->getContent())['token'];
        $this->assertNotSame($token, $replacement);
        $this->postJson(route('vps.network.report', $vps), $report)->assertUnauthorized();
        $vps->forceFill(['network_snapshot' => ['ip' => null]])->save();
        $this->put(route('vps.update', $vps), ['name' => $vps->name, 'public_address' => '8.8.8.8'])->assertRedirect();
        $vps->refresh();
        $this->assertNull($vps->network_snapshot);
        $this->assertNull($vps->network_measurement);
        $this->assertNull($vps->network_measured_at);
        $this->withToken($replacement)->postJson(route('vps.network.report', $vps), $report)->assertUnauthorized();
        Http::fake();
        (new RefreshVpsNetwork($vps->id, 'node.example.com'))->handle(app(VpsNetworkLookup::class));
        Http::assertNothingSent();
    }

    public function test_report_rejects_invalid_or_old_samples_and_ignores_out_of_order_writes(): void
    {
        $this->freezeTime();
        $token = bin2hex(random_bytes(32));
        $vps = $this->makeVps(['network_probe_token_hash' => hash('sha256', $token)]);
        $route = route('vps.network.report', $vps);
        $report = $this->measurement();
        $this->postJson($route, $report)->assertUnauthorized();
        $this->withToken($token)->postJson($route, [...$report, 'sampled_at' => now()->subHour()->timestamp])->assertUnprocessable();
        $this->postJson($route, [...$report, 'egress_ip' => '127.0.0.1'])->assertUnprocessable();
        $invalid = $report;
        $invalid['carriers']['ct']['hops'][0]['ip'] = '10.0.0.1';
        $this->postJson($route, $invalid)->assertUnprocessable();
        $invalid = $report;
        $invalid['carriers']['ct']['target'] = '8.8.8.8';
        $this->postJson($route, $invalid)->assertUnprocessable();
        $this->postJson($route, [...$report, 'ignored' => str_repeat('x', 24000)])->assertUnprocessable();
        $this->assertNull($vps->fresh()->network_measurement);

        $this->postJson($route, $report)->assertNoContent();
        $this->postJson($route, [...$report, 'sampled_at' => now()->subMinute()->timestamp, 'egress_ip' => '1.1.1.1'])->assertNoContent();
        $this->assertSame('8.8.8.8', $vps->fresh()->network_measurement['egress_ip']);
        $this->assertSame(now()->timestamp, $vps->fresh()->network_measured_at->timestamp);
    }

    private function point(string $country, string $city, string $ip, array $stats): array
    {
        return [
            'probe' => ['country' => $country, 'city' => $city, 'asn' => 174, 'network' => 'Cogent'],
            'result' => ['status' => 'finished', 'resolvedAddress' => $ip, 'stats' => $stats],
        ];
    }

    private function measurement(): array
    {
        return [
            'sampled_at' => now()->timestamp,
            'egress_ip' => '8.8.8.8',
            'carriers' => [
                'ct' => ['target' => '219.141.136.12', 'rtt_ms' => null, 'loss' => 100, 'hops' => [
                    ['ttl' => 4, 'ip' => '202.97.51.194', 'asns' => [4134], 'rtt_ms' => 171.2],
                ]],
                'cu' => ['target' => '202.106.0.20', 'rtt_ms' => null, 'loss' => 100, 'hops' => []],
                'cm' => ['target' => '211.136.112.50', 'rtt_ms' => 207.6, 'loss' => 0, 'hops' => []],
            ],
        ];
    }

    private function probeConfig(string $script): array
    {
        $this->assertSame(1, preg_match('/^CONFIG = "([^"]+)"$/m', $script, $matches));

        return json_decode(base64_decode($matches[1], true), true, flags: JSON_THROW_ON_ERROR);
    }
}
