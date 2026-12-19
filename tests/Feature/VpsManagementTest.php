<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Jobs\RefreshVpsNetwork;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\MemberCredential;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\NodeRelease;
use App\Models\Plan;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\NodeAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class VpsManagementTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return [...['name' => '西雅图 01', 'public_address' => 'NODE.EXAMPLE.COM', 'notes' => '  '], ...$overrides];
    }

    public function test_optional_country_override_is_validated_and_only_cleared_explicitly(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('vps.create'))->assertOk()->assertSee('list="vps-countries"', false)->assertSee('value="JP"', false);
        $this->post(route('vps.store'), $this->payload(['country_code' => ' nz ']))->assertSessionHasNoErrors();
        $vps = Vps::sole();
        $this->assertSame('NZ', $vps->country_code);
        $this->get(route('vps.edit', $vps))->assertOk()->assertSee('value="NZ"', false);
        $url = route('vps.update', $vps);
        foreach (['ZZ', 'UK', 'USA', '0', ['US']] as $invalid) {
            $this->put($url, $this->payload(['country_code' => $invalid]))->assertSessionHasErrors('country_code');
        }
        $this->put($url, $this->payload(['name' => 'changed']))->assertSessionHasNoErrors();
        $this->assertSame('NZ', $vps->fresh()->country_code);
        $this->put($url, $this->payload(['country_code' => '']))->assertSessionHasNoErrors();
        $this->assertNull($vps->fresh()->country_code);
    }

    public function test_an_admin_creates_and_updates_vps_with_normalized_unique_address_and_audit(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->get(route('vps.index'))->assertOk()->assertSee('没有已启用的 VPS');
        $this->get(route('vps.index', ['status' => 'all']))->assertOk()->assertSee('还没有 VPS');
        $this->get(route('vps.create'))->assertOk()->assertSee('公网地址');

        $this->post(route('vps.store'), $this->payload())->assertRedirect();
        $vps = Vps::sole();
        $this->assertSame('西雅图 01', $vps->name);
        $this->assertSame('node.example.com', $vps->public_address);
        $this->assertNull($vps->notes);
        $this->assertTrue($vps->is_active);
        $created = VpsOperation::sole();
        $this->assertSame('created', $created->action);
        $this->assertSame($admin->id, $created->actor_id);
        $this->assertSame(['name' => '西雅图 01', 'country_code' => null, 'public_address' => 'node.example.com', 'auto_sync_public_address' => true, 'notes' => null, 'is_active' => true,
            'telecom_route' => null, 'unicom_route' => null, 'mobile_route' => null, 'ingress_mbps' => null, 'egress_mbps' => null], $created->values_after);

        $this->post(route('vps.store'), $this->payload(['name' => '重复地址']))->assertSessionHasErrors('public_address');
        $this->assertDatabaseCount('vps', 1);

        $this->put(route('vps.update', $vps), $this->payload([
            'name' => '东京 02', 'public_address' => '2001:0db8::1', 'notes' => '仅管理员可见',
        ]))->assertRedirect(route('vps.show', $vps));
        $vps->refresh();
        $this->assertSame('东京 02', $vps->name);
        $this->assertSame('2001:db8::1', $vps->public_address);
        $this->assertSame('仅管理员可见', $vps->notes);
        $updated = VpsOperation::orderByDesc('id')->first();
        $this->assertSame('updated', $updated->action);
        $this->assertSame(['name' => '西雅图 01', 'country_code' => null, 'public_address' => 'node.example.com', 'auto_sync_public_address' => true, 'notes' => null, 'is_active' => true,
            'telecom_route' => null, 'unicom_route' => null, 'mobile_route' => null, 'ingress_mbps' => null, 'egress_mbps' => null], $updated->values_before);

        $this->put(route('vps.update', $vps), $this->payload([
            'name' => '东京 02', 'public_address' => '2001:db8::1', 'notes' => '仅管理员可见',
        ]))->assertRedirect();
        $this->assertDatabaseCount('vps_operations', 2);
    }

    public function test_admin_can_configure_clear_and_audit_each_carrier_and_port_speed(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('vps.create'))->assertOk()->assertSee('移动线路')->assertSee('CN2 GIA')->assertDontSee('CN2 GT');
        $specs = ['telecom_route' => 'CN2 GIA', 'unicom_route' => '直连', 'mobile_route' => 'CN2 GIA', 'ingress_mbps' => '1000', 'egress_mbps' => '300'];
        $this->post(route('vps.store'), $this->payload($specs))->assertSessionHasNoErrors();
        $vps = Vps::sole();
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('电信 CN2 GIA · 联通 直连 · 移动 CN2 GIA · 整机入站 1 Gbps · 整机出站 300 Mbps');
        $this->put(route('vps.update', $vps), $this->payload(['telecom_route' => 'CN2 GT', 'ingress_mbps' => 0, 'egress_mbps' => '1.5']))
            ->assertSessionHasErrors(['telecom_route', 'ingress_mbps', 'egress_mbps']);
        $this->put(route('vps.update', $vps), $this->payload(['telecom_route' => '', 'egress_mbps' => null]))->assertSessionHasNoErrors();
        $op = VpsOperation::latest('id')->first();
        $this->assertSame('CN2 GIA', $op->values_before['telecom_route']);
        $this->assertNull($op->values_after['telecom_route']);
        $this->assertSame(['联通 直连', '移动 CN2 GIA', '整机入站 1 Gbps'], $vps->refresh()->networkSpecs());
    }

    public function test_address_change_reports_inherited_nodes_and_only_changes_their_effective_address(): void
    {
        $vps = $this->makeVps();
        $inherited = $this->makeNode(['name' => '继承', 'port' => 10001], $vps);
        $overridden = $this->makeNode(['name' => '覆盖', 'port' => 10002, 'connect_address' => 'edge.example.com'], $vps);
        $this->signIn(User::factory()->admin()->create());

        $this->put(route('vps.update', $vps), $this->payload(['name' => '新名称', 'public_address' => 'new.example.com']))
            ->assertRedirect()->assertSessionHas('status', fn (string $status) => str_contains($status, '1 个继承地址'));

        $this->assertSame('new.example.com', $inherited->fresh()->connectionAddress());
        $this->assertSame('edge.example.com', $overridden->fresh()->connectionAddress());
        $this->assertSame('edge.example.com', $overridden->connect_address);
        $this->assertSame('new.example.com', $inherited->fresh()->vps->public_address);
        $this->assertDatabaseCount('vps_operations', 1);
    }

    public function test_vps_detail_lists_nodes_and_counts_communication(): void
    {
        $vps = $this->makeVps();
        $online = $this->makeNode(['name' => '在线节点', 'port' => 10001, 'last_seen_at' => now()], $vps);
        $this->makeNode(['name' => '未通信节点', 'port' => 10002], $vps);
        $online->forceFill(['last_seen_at' => now()])->save();
        $this->signIn(User::factory()->admin()->create());

        $this->get(route('vps.index'))->assertOk()
            ->assertViewHas('vps', fn ($page) => $page->first()->nodes_count === 2 && $page->first()->communicating_nodes_count === 1);
        $this->get(route('vps.show', $vps))->assertOk()->assertSee('在线节点')->assertSee('未通信节点')->assertSee('继承 VPS 地址');
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_addresses_are_rejected_without_writes(mixed $address): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('vps.store'), $this->payload(['public_address' => $address]))->assertSessionHasErrors('public_address');
        $this->assertDatabaseCount('vps', 0);
    }

    public static function invalidAddresses(): array
    {
        return [
            ['https://node.example.com'], ['node.example.com:443'], ['node.example.com/path'], ['bad..example'],
            ['-bad.example'], ['256.1.2.3'], ['[2001:db8::1]'], [str_repeat('a', 64).'.example'], ['节点.example'],
            ['node.example.com.'], [''], [[]],
        ];
    }

    #[DataProvider('restrictedActors')]
    public function test_restricted_actors_cannot_access_vps_management(string $actor): void
    {
        $vps = $this->makeVps();
        if ($actor !== 'guest') {
            $viewer = User::factory()->create(['is_admin' => $actor !== 'member', 'is_active' => $actor !== 'inactive']);
            $this->signIn($viewer);
            if ($actor === 'invalid session') {
                $this->withSession(['auth_version' => $viewer->auth_version - 1]);
            }
        }
        foreach ([['get', route('vps.index')], ['get', route('vps.create')], ['get', route('vps.show', $vps)],
            ['get', route('vps.edit', $vps)], ['post', route('vps.store'), $this->payload()],
            ['put', route('vps.update', $vps), $this->payload(['name' => '未授权'])],
            ['post', route('vps.sync-observed-address', $vps)],
            ['patch', route('vps.status', $vps), ['is_active' => '0']]] as $request) {
            $method = array_shift($request);
            $response = $this->{$method}(...$request);
            if ($actor === 'member') {
                $response->assertForbidden();
            } else {
                $response->assertRedirect(route('login'));
            }
        }
        $this->assertDatabaseCount('vps', 1);
        $this->assertDatabaseCount('vps_operations', 0);
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['member'], ['inactive'], ['invalid session']];
    }

    public function test_vps_with_nodes_cannot_be_hard_deleted(): void
    {
        $vps = $this->makeVps();
        $this->makeNode([], $vps);

        $this->assertForeignKeyRestriction($this->assertDatabaseRestricts(fn () => $vps->delete(), 'A VPS with nodes must not be deleted.'));
        $this->assertDatabaseCount('vps', 1);
    }

    public function test_vps_without_nodes_can_be_deleted_directly(): void
    {
        $vps = $this->makeVps();
        $vps->delete();
        $this->assertDatabaseCount('vps', 0);
    }

    public function test_disabling_a_vps_disables_all_active_nodes_records_audits_and_blocks_access(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $group = AccessGroup::create(['name' => '共享组', 'is_active' => true]);
        $plan = Plan::create(['name' => '基础套餐', 'quota_gib' => 100, 'reset_mode' => 'site_default', 'is_active' => true]);
        $plan->accessGroups()->sync([$group->id]);
        MemberAssignment::create(['user_id' => $member->id, 'plan_id' => $plan->id, 'assigned_at' => now()]);
        $credential = MemberCredential::forceCreate([
            'user_id' => $member->id,
            'connection_uuid' => (string) Str::uuid(),
            'subscription_token' => bin2hex(random_bytes(32)),
            'subscription_token_hash' => hash('sha256', 'seed'),
            'connection_version' => 1,
            'subscription_version' => 1,
            'connection_rotated_at' => now(),
            'subscription_rotated_at' => now(),
        ]);

        $targetVps = $this->makeVps(['name' => 'CC-LAX', 'public_address' => 'cc-lax.example.com']);
        $otherVps = $this->makeVps(['name' => 'RN-SEA', 'public_address' => 'rn-sea.example.com']);

        $activeKey = bin2hex(random_bytes(32));
        $nodeA = $this->makeNode(['name' => 'US-3', 'port' => 50001, 'is_active' => true, 'api_key' => $activeKey], $targetVps);
        $nodeB = $this->makeNode(['name' => 'US-3-VLESS', 'port' => 443, 'is_active' => true], $targetVps);
        $nodeAlreadyOff = $this->makeNode(['name' => 'US-3-OLD', 'port' => 31443, 'is_active' => false], $targetVps);
        $otherNode = $this->makeNode(['name' => 'US-2', 'port' => 50001, 'is_active' => true], $otherVps);

        foreach ([$nodeA, $nodeB, $nodeAlreadyOff, $otherNode] as $node) {
            $node->accessGroups()->sync([$group->id]);
        }

        $this->assertSame(
            [$nodeA->id, $nodeB->id, $otherNode->id],
            app(NodeAccess::class)->nodes($credential)->pluck('id')->all(),
        );

        $this->signIn($admin);
        $this->patch(route('vps.status', $targetVps), ['is_active' => '0'])
            ->assertRedirect(route('vps.show', $targetVps))
            ->assertSessionHas('status', 'VPS 已停用，并已停用其下 2 个节点。');

        $this->assertFalse($targetVps->fresh()->is_active);
        $this->assertFalse($nodeA->fresh()->is_active);
        $this->assertFalse($nodeB->fresh()->is_active);
        $this->assertFalse($nodeAlreadyOff->fresh()->is_active);
        $this->assertTrue($otherVps->fresh()->is_active);
        $this->assertTrue($otherNode->fresh()->is_active);

        $vpsOp = VpsOperation::sole();
        $this->assertSame('disabled', $vpsOp->action);
        $this->assertSame($admin->id, $vpsOp->actor_id);
        $this->assertTrue($vpsOp->values_before['is_active']);
        $this->assertFalse($vpsOp->values_after['is_active']);

        $nodeOps = NodeOperation::orderBy('id')->get();
        $this->assertCount(2, $nodeOps);
        $this->assertSame([$nodeA->id, $nodeB->id], $nodeOps->pluck('node_id')->all());
        $this->assertSame(['disabled', 'disabled'], $nodeOps->pluck('action')->all());
        $this->assertSame([$admin->id, $admin->id], $nodeOps->pluck('actor_id')->all());
        $this->assertTrue((bool) $nodeOps[0]->values_before['is_active']);
        $this->assertFalse((bool) $nodeOps[0]->values_after['is_active']);

        // Repeating disable is idempotent and writes no duplicate audits.
        $this->patch(route('vps.status', $targetVps), ['is_active' => '0'])
            ->assertRedirect(route('vps.show', $targetVps))
            ->assertSessionHas('status', 'VPS 已停用。');
        $this->assertDatabaseCount('vps_operations', 1);
        $this->assertDatabaseCount('node_operations', 2);

        // Subscriptions and node API immediately exclude the disabled VPS and its nodes.
        $this->assertSame([$otherNode->id], app(NodeAccess::class)->nodes($credential)->pluck('id')->all());
        $this->withHeaders([
            'X-Nanmonee-Node-Id' => (string) $nodeA->id,
            'Authorization' => 'Bearer '.$activeKey,
        ])->get('https://panel.example.test/api/node/v1/users')->assertForbidden();

        // Status filtering on VPS index works as expected.
        $this->get(route('vps.index'))->assertOk()->assertSee('RN-SEA')->assertDontSee('CC-LAX');
        $this->get(route('vps.index', ['status' => 'inactive']))->assertOk()->assertSee('CC-LAX')->assertDontSee('RN-SEA');
        $this->get(route('vps.index', ['status' => 'all']))->assertOk()->assertSee('CC-LAX')->assertSee('RN-SEA');

        // Operation history shows the VPS status change cleanly.
        $this->get(route('operations.index', ['type' => 'vps']))->assertOk()->assertSee('停用');
    }

    public function test_inactive_vps_blocks_node_enable_node_creation_upgrades_and_network_refresh_until_reenabled(): void
    {
        $admin = User::factory()->admin()->create();
        $token = bin2hex(random_bytes(32));
        $vps = $this->makeVps([
            'name' => 'CC-LAX',
            'public_address' => 'cc-lax.example.com',
            'network_snapshot' => ['ip' => '1.2.3.4'],
            'updater_token_hash' => hash('sha256', $token),
        ]);
        $activeVps = $this->makeVps([
            'name' => 'RN-SEA',
            'public_address' => 'rn-sea.example.com',
            'network_snapshot' => ['ip' => '5.6.7.8'],
        ]);
        $release = NodeRelease::create([
            'version' => '0.20.0',
            'download_base' => 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.20.0',
            'node_sha256' => str_repeat('a', 64),
            'updater_sha256' => str_repeat('b', 64),
            'nodectl_sha256' => str_repeat('c', 64),
            'is_active' => true,
        ]);
        $node = $this->makeNode(['name' => 'US-3', 'port' => 50001, 'is_active' => true], $vps);

        $this->signIn($admin);
        $this->patch(route('vps.status', $vps), ['is_active' => '0'])->assertRedirect();
        $this->assertFalse($vps->fresh()->is_active);
        $this->assertFalse($node->fresh()->is_active);

        // Enabling a node under an inactive VPS is rejected.
        $this->patch(route('nodes.status', $node), ['is_active' => '1'])
            ->assertSessionHasErrors('is_active');
        $this->assertFalse($node->fresh()->is_active);
        $this->assertDatabaseCount('node_operations', 1);

        // Creating a node under an inactive VPS is rejected and hidden from selector.
        $this->get(route('nodes.create'))->assertOk()->assertSee('RN-SEA')->assertDontSee('CC-LAX');
        $this->get(route('vps.nodes.create', $vps))->assertRedirect(route('vps.show', $vps))->assertSessionHasErrors('vps');
        $this->post(route('nodes.store', $vps), [
            'name' => '新节点',
            'protocol' => NodeProtocol::Vless->value,
            'port' => '31443',
            'server_name' => 'www.microsoft.com',
            'handshake_address' => 'www.microsoft.com',
            'handshake_port' => '443',
            'sort_order' => '0',
        ])->assertSessionHasErrors('vps');
        $this->assertDatabaseCount('nodes', 1);

        // Requesting an upgrade on an inactive VPS is rejected, and updater polls receive noop.
        $this->post(route('vps.upgrade.request', $vps), ['node_release_id' => (string) $release->id])->assertStatus(409);
        $this->withHeaders([
            'X-Nanmonee-Vps-Id' => (string) $vps->id,
            'Authorization' => 'Bearer '.$token,
        ])->postJson('https://panel.example.test/api/vps/updater/v1/check', [
            'updater_version' => '0.19.0',
            'current_version' => '0.19.0',
            'current_release' => 'releases/0.19.0',
            'result' => null,
        ])->assertOk()->assertJson(['action' => 'noop', 'reason' => 'vps_inactive']);

        // Scheduled network refresh skips inactive VPS records.
        Queue::fake();
        $this->artisan('vps:refresh-network')->assertSuccessful();
        Queue::assertPushed(RefreshVpsNetwork::class, 1);
        Queue::assertPushed(RefreshVpsNetwork::class, fn (RefreshVpsNetwork $job): bool => $job->vpsId === $activeVps->id);

        // Re-enabling the VPS keeps its nodes disabled, and allows manual re-enable afterwards.
        $this->patch(route('vps.status', $vps), ['is_active' => '1'])
            ->assertRedirect(route('vps.show', $vps))
            ->assertSessionHas('status', 'VPS 已启用，所属节点保持停用状态，请按需手动启用。');
        $this->assertTrue($vps->fresh()->is_active);
        $this->assertFalse($node->fresh()->is_active);

        $latestVpsOp = VpsOperation::orderByDesc('id')->first();
        $this->assertSame('enabled', $latestVpsOp->action);
        $this->assertFalse($latestVpsOp->values_before['is_active']);
        $this->assertTrue($latestVpsOp->values_after['is_active']);

        $this->patch(route('nodes.status', $node), ['is_active' => '1'])->assertRedirect(route('nodes.edit', $node));
        $this->assertTrue($node->fresh()->is_active);
    }
}
