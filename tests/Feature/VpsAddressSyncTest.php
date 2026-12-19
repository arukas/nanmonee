<?php

namespace Tests\Feature;

use App\Jobs\RefreshVpsNetwork;
use App\Models\AdminMcpToken;
use App\Models\Node;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\VpsAddressSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class VpsAddressSyncTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-19T12:00:00Z'));
    }

    private function pollFrom(Node $node, string $remoteAddr, string $resource = 'config')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->get('https://localhost/api/node/v1/'.$resource, [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$node->api_key,
                'X-Nanmonee-Node-Id' => (string) $node->id,
            ]);
    }

    private function networkSnapshot(string $ip): array
    {
        $at = now()->timestamp;

        return [
            'ip' => $ip,
            'checked_at' => $at,
            'asn' => ['ok' => true, 'at' => $at, 'data' => null],
            'profile' => ['ok' => true, 'at' => $at, 'data' => null],
            'tier1' => ['ok' => true, 'at' => $at, 'data' => null],
            'latency' => ['ok' => true, 'at' => $at, 'data' => null],
        ];
    }

    public function test_literal_ipv4_vps_auto_syncs_after_confirmation_window_and_records_system_audit(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $probeHash = hash('sha256', str_repeat('a', 64));
        $vps = $this->makeVps([
            'name' => 'bf-tyo',
            'public_address' => '216.23.87.26',
            'network_snapshot' => $this->networkSnapshot('216.23.87.26'),
            'network_measurement' => [
                'sampled_at' => now()->timestamp,
                'egress_ip' => '216.23.87.26',
                'carriers' => [
                    'ct' => ['target' => config('vps-network.carriers.ct.ip'), 'rtt_ms' => 50, 'loss' => 0, 'hops' => []],
                    'cu' => ['target' => config('vps-network.carriers.cu.ip'), 'rtt_ms' => 50, 'loss' => 0, 'hops' => []],
                    'cm' => ['target' => config('vps-network.carriers.cm.ip'), 'rtt_ms' => 50, 'loss' => 0, 'hops' => []],
                ],
            ],
            'network_measured_at' => now(),
            'network_probe_token_hash' => $probeHash,
            'unlock_snapshot' => ['egress_ipv4' => '216.23.87.26', 'services' => []],
            'unlock_checked_at' => now(),
        ]);
        $inherited = $this->makeNode(['name' => 'JP-1', 'port' => 31443, 'is_active' => true], $vps);
        $overridden = $this->makeNode(['name' => 'JP-Edge', 'port' => 31444, 'is_active' => true, 'connect_address' => 'edge.example.com'], $vps);

        // First poll from new IP only observes; does not immediately overwrite.
        $this->pollFrom($inherited, '109.111.58.40')->assertOk();
        $vps->refresh();
        $this->assertSame('216.23.87.26', $vps->public_address);
        $this->assertSame('109.111.58.40', $vps->observed_ip);
        $this->assertSame('109.111.58.40', $inherited->fresh()->last_seen_ip);
        $this->assertTrue($vps->hasObservedIpMismatch());
        $this->assertDatabaseCount('vps_operations', 0);

        // VPS index and detail pages highlight the drift before confirmation completes.
        $this->signIn($admin);
        $this->get(route('vps.index'))->assertOk()->assertSee('IP 变动')->assertSee('109.111.58.40');
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('立即同步为 109.111.58.40')->assertSeeInOrder(['来源', '109.111.58.40']);

        // Polling before the confirmation window finishes still holds off.
        $this->travel(VpsAddressSync::CONFIRMATION_SECONDS - 1)->seconds();
        $this->pollFrom($inherited, '109.111.58.40', 'users')->assertOk();
        $this->assertSame('216.23.87.26', $vps->fresh()->public_address);
        $this->assertDatabaseCount('vps_operations', 0);

        // Reaching confirmation window triggers automatic sync.
        $this->travel(1)->seconds();
        $this->pollFrom($inherited, '109.111.58.40', 'config')->assertOk();

        $vps->refresh();
        $this->assertSame('109.111.58.40', $vps->public_address);
        $this->assertSame('109.111.58.40', $vps->observed_ip);
        $this->assertFalse($vps->hasObservedIpMismatch());
        $this->assertSame('109.111.58.40', $inherited->fresh()->connectionAddress());
        $this->assertSame('edge.example.com', $overridden->fresh()->connectionAddress());
        $this->assertNull($vps->network_snapshot);
        $this->assertNull($vps->network_measurement);
        $this->assertNull($vps->network_measured_at);
        $this->assertSame($probeHash, $vps->network_probe_token_hash);
        $this->assertNull($vps->unlock_snapshot);
        $this->assertNull($vps->unlock_checked_at);

        Queue::assertPushed(RefreshVpsNetwork::class, fn (RefreshVpsNetwork $job): bool => $job->vpsId === $vps->id && $job->address === '109.111.58.40');

        $op = VpsOperation::sole();
        $this->assertSame('address_synced', $op->action);
        $this->assertNull($op->actor_id);
        $this->assertSame('216.23.87.26', $op->values_before['public_address']);
        $this->assertSame('109.111.58.40', $op->values_after['public_address']);

        $this->get(route('operations.index', ['type' => 'vps', 'action' => 'address_synced']))
            ->assertOk()
            ->assertSee('自动同步公网地址')
            ->assertSee('系统 / 本地命令')
            ->assertSee('216.23.87.26')
            ->assertSee('109.111.58.40');
    }

    public function test_auto_sync_preserves_fresh_unlock_snapshot_that_already_tested_the_new_ip(): void
    {
        $vps = $this->makeVps([
            'public_address' => '216.23.87.26',
            'unlock_snapshot' => ['egress_ipv4' => '109.111.58.40', 'services' => ['google' => ['ipv4' => ['status' => 'unlocked', 'region' => 'JP'], 'ipv6' => null]]],
            'unlock_checked_at' => now()->subMinutes(5),
        ]);
        $node = $this->makeNode(['is_active' => true], $vps);

        $this->pollFrom($node, '109.111.58.40')->assertOk();
        $this->travel(VpsAddressSync::CONFIRMATION_SECONDS)->seconds();
        $this->pollFrom($node, '109.111.58.40', 'users')->assertOk();

        $vps->refresh();
        $this->assertSame('109.111.58.40', $vps->public_address);
        $this->assertSame('109.111.58.40', $vps->unlock_snapshot['egress_ipv4']);
        $this->assertNotNull($vps->unlock_checked_at);
    }

    public function test_disabled_auto_sync_holds_address_until_admin_manually_applies_observed_ip(): void
    {
        $admin = User::factory()->admin()->create();
        $vps = $this->makeVps([
            'public_address' => '216.23.87.26',
            'auto_sync_public_address' => false,
        ]);
        $node = $this->makeNode(['is_active' => true], $vps);

        $this->pollFrom($node, '109.111.58.40')->assertOk();
        $this->travel(VpsAddressSync::CONFIRMATION_SECONDS + 30)->seconds();
        $this->pollFrom($node, '109.111.58.40', 'users')->assertOk();

        $this->assertSame('216.23.87.26', $vps->fresh()->public_address);
        $this->assertSame('109.111.58.40', $vps->fresh()->observed_ip);
        $this->assertDatabaseCount('vps_operations', 0);

        $this->signIn($admin);
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('已关闭自动跟随')->assertSee('立即同步为 109.111.58.40');
        $this->post(route('vps.sync-observed-address', $vps))
            ->assertRedirect(route('vps.show', $vps))
            ->assertSessionHas('status', '公网地址已同步为 109.111.58.40；影响 1 个继承地址的节点，客户端需更新订阅。');

        $this->assertSame('109.111.58.40', $vps->fresh()->public_address);
        $op = VpsOperation::sole();
        $this->assertSame('updated', $op->action);
        $this->assertSame($admin->id, $op->actor_id);
        $this->assertSame('109.111.58.40', $op->values_after['public_address']);
    }

    public function test_domain_address_and_cross_family_ip_are_never_auto_overwritten(): void
    {
        $domainVps = $this->makeVps([
            'public_address' => 'bf-tyo.example.com',
            'network_snapshot' => $this->networkSnapshot('216.23.87.26'),
        ]);
        $domainNode = $this->makeNode(['is_active' => true], $domainVps);

        $ipv4Vps = $this->makeVps(['public_address' => '216.23.87.26']);
        $ipv4Node = $this->makeNode(['is_active' => true], $ipv4Vps);

        $this->pollFrom($domainNode, '109.111.58.40')->assertOk();
        $this->pollFrom($ipv4Node, '2606:4700:4700::1111')->assertOk();
        $this->travel(VpsAddressSync::CONFIRMATION_SECONDS + 10)->seconds();
        $this->pollFrom($domainNode, '109.111.58.40', 'users')->assertOk();
        $this->pollFrom($ipv4Node, '2606:4700:4700::1111', 'users')->assertOk();

        $domainVps->refresh();
        $ipv4Vps->refresh();
        $this->assertSame('bf-tyo.example.com', $domainVps->public_address);
        $this->assertSame('109.111.58.40', $domainVps->observed_ip);
        $this->assertTrue($domainVps->hasObservedIpMismatch());
        $this->assertFalse($domainVps->canApplyObservedIp());

        $this->assertSame('216.23.87.26', $ipv4Vps->public_address);
        $this->assertSame('2606:4700:4700::1111', $ipv4Vps->observed_ip);
        $this->assertFalse($ipv4Vps->hasObservedIpMismatch());
        $this->assertDatabaseCount('vps_operations', 0);

        $this->signIn(User::factory()->admin()->create());
        $this->get(route('vps.show', $domainVps))
            ->assertOk()
            ->assertSee('域名地址不会自动改写')
            ->assertDontSee('立即同步为');
        $this->post(route('vps.sync-observed-address', $domainVps))
            ->assertRedirect(route('vps.show', $domainVps))
            ->assertSessionHas('status', '当前没有可应用的同协议族观测 IP。');
        $this->assertSame('bf-tyo.example.com', $domainVps->fresh()->public_address);
    }

    public function test_private_ips_multi_node_split_brain_and_address_conflicts_fail_safely(): void
    {
        $existing = $this->makeVps(['name' => '其他主机', 'public_address' => '109.111.58.40']);
        $vps = $this->makeVps(['name' => 'bf-tyo', 'public_address' => '216.23.87.26']);
        $nodeA = $this->makeNode(['port' => 31443, 'is_active' => true], $vps);
        $nodeB = $this->makeNode(['port' => 31444, 'is_active' => true], $vps);

        // Private / loopback peers are ignored.
        $this->pollFrom($nodeA, '10.0.0.5')->assertOk();
        $this->assertNull($nodeA->fresh()->last_seen_ip);
        $this->assertNull($vps->fresh()->observed_ip);

        // Address owned by another VPS never causes a 500 or overwrites.
        $this->travel(5)->seconds();
        $this->pollFrom($nodeA, '109.111.58.40')->assertOk();
        $this->travel(VpsAddressSync::CONFIRMATION_SECONDS)->seconds();
        $this->pollFrom($nodeA, '109.111.58.40', 'users')->assertOk();
        $this->assertSame('216.23.87.26', $vps->fresh()->public_address);
        $this->assertSame('109.111.58.40', $vps->fresh()->observed_ip);

        $this->signIn(User::factory()->admin()->create());
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('已被「'.$existing->name.'」占用');
        $this->post(route('vps.sync-observed-address', $vps))->assertSessionHasErrors('public_address');

        // Split-brain across active siblings on the same VPS holds off auto-sync.
        $this->travel(5)->seconds();
        $this->pollFrom($nodeA, '1.1.1.1')->assertOk();
        $this->travel(30)->seconds();
        $this->pollFrom($nodeB, '216.23.87.26')->assertOk();
        $this->travel(35)->seconds();
        $this->pollFrom($nodeA, '1.1.1.1', 'users')->assertOk();
        $this->assertSame('216.23.87.26', $vps->fresh()->public_address);

        // Once both active siblings move to the new IP and stay stable, sync succeeds.
        $this->pollFrom($nodeB, '1.1.1.1')->assertOk();
        $this->travel(VpsAddressSync::CONFIRMATION_SECONDS)->seconds();
        $this->pollFrom($nodeA, '1.1.1.1', 'config')->assertOk();
        $this->assertSame('1.1.1.1', $vps->fresh()->public_address);
    }

    public function test_manual_address_edit_resets_observation_and_mcp_exposes_sync_fields(): void
    {
        config(['admin-mcp.enabled' => true, 'app.url' => 'https://panel.example']);
        $admin = User::factory()->admin()->create();
        [$write] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);

        $vps = $this->makeVps(['public_address' => '216.23.87.26']);
        $node = $this->makeNode(['is_active' => true], $vps);

        $this->pollFrom($node, '216.23.87.26')->assertOk();
        $this->travel(120)->seconds();

        // Admin manually switches public_address and toggles auto_sync off.
        $this->signIn($admin);
        $this->put(route('vps.update', $vps), [
            'name' => $vps->name,
            'public_address' => '8.8.8.8',
            'auto_sync_public_address' => '0',
        ])->assertRedirect(route('vps.show', $vps));

        $vps->refresh();
        $this->assertFalse($vps->auto_sync_public_address);
        $this->assertNull($vps->observed_ip);
        $this->assertNull($vps->observed_ip_since);

        // Even after re-enabling auto_sync, a single poll from the old IP cannot immediately revert it.
        $this->mcpTool($write, 'vps_update', [
            'vps_id' => $vps->id,
            'name' => $vps->name,
            'public_address' => '8.8.8.8',
            'auto_sync_public_address' => true,
            'idempotency_key' => 'reenable-auto-sync',
        ])->assertOk();
        $this->assertTrue($vps->fresh()->auto_sync_public_address);

        $this->travel(10)->seconds();
        $this->pollFrom($node, '216.23.87.26')->assertOk();
        $this->assertSame('8.8.8.8', $vps->fresh()->public_address);

        $this->mcpTool($write, 'vps_get', ['vps_id' => $vps->id])
            ->assertOk()
            ->assertJsonPath('result.structuredContent.auto_sync_public_address', true)
            ->assertJsonPath('result.structuredContent.observed_ip', '216.23.87.26')
            ->assertJsonPath('result.structuredContent.observed_ip_mismatch', true)
            ->assertJsonPath('result.structuredContent.nodes.0.last_seen_ip', '216.23.87.26');
    }
}
