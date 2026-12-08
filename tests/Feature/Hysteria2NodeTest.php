<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\Plan;
use App\Models\User;
use App\Services\MemberCredentialService;
use App\Services\OperationHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class Hysteria2NodeTest extends TestCase
{
    use RefreshDatabase;

    private function payload(): array
    {
        return [
            'name' => 'Hysteria2 测试节点', 'protocol' => NodeProtocol::Hysteria2->value, 'port' => 31445, 'server_name' => 'node.example.com',
            'tls_certificate_path' => '/etc/nanmonee/tls/fullchain.pem',
            'tls_private_key_path' => '/etc/nanmonee/tls/privkey.pem', 'sort_order' => 0,
        ];
    }

    private function createNode(): Node
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps(['public_address' => 'node.example.com']);
        $this->post(route('nodes.store', $vps), $this->payload())->assertRedirect();

        return Node::sole();
    }

    private function headers(Node $node): array
    {
        return ['Authorization' => 'Bearer '.$node->api_key, 'X-Nanmonee-Node-Id' => (string) $node->id];
    }

    public function test_hysteria_management_requires_only_its_parameters_and_keeps_protocol_and_credentials_stable(): void
    {
        $node = $this->createNode();
        $this->assertFalse($node->is_active);
        foreach (['handshake_address', 'handshake_port', 'reality_private_key', 'reality_public_key', 'reality_short_id'] as $field) {
            $this->assertNull($node->$field);
        }
        $this->assertSame($this->payload()['tls_certificate_path'], $node->tls_certificate_path);
        $this->get(route('nodes.edit', $node))->assertOk()->assertSee('TLS 证书')->assertSee('私钥文件路径');
        $key = $node->getRawOriginal('api_key');
        $this->put(route('nodes.update', $node), [...$this->payload(), 'handshake_address' => 'ignored.invalid', 'handshake_port' => 1])->assertRedirect();
        $this->assertNull($node->fresh()->handshake_address);
        $this->assertSame($key, $node->fresh()->getRawOriginal('api_key'));
        $this->assertDatabaseCount('node_operations', 1);
        $this->put(route('nodes.update', $node), [...$this->payload(), 'protocol' => NodeProtocol::Vless->value,
            'handshake_address' => 'www.apple.com', 'handshake_port' => 443])->assertSessionHasErrors('protocol');
        $this->assertSame(NodeProtocol::Hysteria2, $node->fresh()->protocol);
        $this->assertSame($this->payload()['tls_private_key_path'], NodeOperation::sole()->values_after['tls_private_key_path']);
    }

    #[DataProvider('invalidPaths')]
    public function test_certificate_paths_must_be_explicit_absolute_files(mixed $path): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('nodes.store', $this->makeVps(['public_address' => 'node.example.com'])), [...$this->payload(), 'tls_certificate_path' => $path])
            ->assertSessionHasErrors('tls_certificate_path');
        $this->assertDatabaseCount('nodes', 0);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public static function invalidPaths(): array
    {
        return [[null], ['relative/fullchain.pem'], ['/'], ["/etc/key\n.pem"], [['/etc/key.pem']]];
    }

    public function test_salamander_edits_reject_invalid_secrets_and_never_flash_them(): void
    {
        $node = $this->createNode();
        $url = route('nodes.update', $node);
        foreach (['', 'abc', 'contains,comma', "break\nline", ' secret'] as $invalid) {
            $this->put($url, [...$this->payload(), 'hysteria2_obfs_action' => 'set', 'hysteria2_obfs_password' => $invalid])
                ->assertSessionHasErrors('hysteria2_obfs_password')->assertSessionMissing('_old_input.hysteria2_obfs_password');
        }
        $this->put($url, [...$this->payload(), 'hysteria2_obfs_action' => 'disable', 'hysteria2_obfs_password' => 'conflicting'])
            ->assertSessionHasErrors('hysteria2_obfs_password');
        $this->post(route('nodes.store', $node->vps), [...$this->payload(), 'protocol' => 'anytls', 'port' => 8443, 'hysteria2_obfs_action' => 'rotate'])
            ->assertSessionHasErrors('hysteria2_obfs_action');
        $this->assertNull($node->fresh()->hysteria2_obfs_password);
    }

    public function test_an_admin_can_create_update_and_clear_a_port_hopping_range_with_audits(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps(['public_address' => 'node.example.com']);

        $this->post(route('nodes.store', $vps), [...$this->payload(), 'hysteria2_ports' => '50001-54999'])
            ->assertRedirect(route('nodes.edit', Node::sole()))
            ->assertSessionHasNoErrors();

        $node = Node::sole();
        $this->assertSame('50001-54999', $node->hysteria2_ports);
        $created = NodeOperation::sole();
        $this->assertSame('50001-54999', $created->values_after['hysteria2_ports']);
        $changes = app(OperationHistory::class)->changes((object) [
            'type' => 'node', 'values_before' => null, 'values_after' => json_encode($created->values_after),
        ]);
        $this->assertArrayHasKey('Hysteria2 端口跳跃范围', $changes);

        $this->get(route('nodes.edit', $node))
            ->assertOk()
            ->assertSee('Hysteria2 端口跳跃范围')
            ->assertSee('name="hysteria2_ports"', false)
            ->assertSee('value="50001-54999"', false)
            ->assertSee('data-node-protocol="hysteria2"', false);

        $this->put(route('nodes.update', $node), [...$this->payload(), 'connect_port' => 50001, 'hysteria2_ports' => '50010-54999'])
            ->assertRedirect(route('nodes.edit', $node))
            ->assertSessionHasNoErrors();
        $this->assertSame('50010-54999', $node->fresh()->hysteria2_ports);
        $this->assertSame(50001, $node->fresh()->connect_port);

        $this->put(route('nodes.update', $node), [...$this->payload(), 'connect_port' => 50001, 'hysteria2_ports' => ''])
            ->assertRedirect(route('nodes.edit', $node))
            ->assertSessionHasNoErrors();
        $this->assertNull($node->fresh()->hysteria2_ports);

        $operations = NodeOperation::orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'updated'], $operations->pluck('action')->all());
        $this->assertSame('50010-54999', $operations[1]->values_after['hysteria2_ports']);
        $this->assertNull($operations[2]->values_after['hysteria2_ports']);
    }

    #[DataProvider('invalidPortRanges')]
    public function test_invalid_port_hopping_ranges_do_not_create_nodes_or_audits(string $range): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('nodes.store', $this->makeVps()), [...$this->payload(), 'hysteria2_ports' => $range])
            ->assertSessionHasErrors('hysteria2_ports');

        $this->assertDatabaseCount('nodes', 0);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public static function invalidPortRanges(): array
    {
        return [
            'missing range' => ['50001'],
            'zero start' => ['0-50001'],
            'zero end' => ['50001-0'],
            'start too large' => ['65536-65540'],
            'end too large' => ['50001-65536'],
            'reversed' => ['54999-50001'],
            'multiple ranges' => ['50001-50010,50021-50030'],
            'spaces' => ['50001 - 54999'],
            'text' => ['start-end'],
            'negative' => ['-1-500'],
        ];
    }

    public function test_other_protocols_ignore_port_hopping_and_disable_its_field(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps();
        $this->post(route('nodes.store', $vps), [
            'name' => 'VLESS', 'protocol' => NodeProtocol::Vless->value, 'port' => 31443,
            'server_name' => 'www.microsoft.com', 'handshake_address' => 'www.microsoft.com',
            'handshake_port' => 443, 'sort_order' => 0, 'hysteria2_ports' => 'not-a-range',
            'hysteria2_up_mbps' => 'invalid', 'hysteria2_down_mbps' => 0,
        ])->assertSessionHasNoErrors();

        $node = Node::sole();
        $this->assertNull($node->hysteria2_ports);
        $this->assertNull($node->hysteria2_up_mbps);
        $this->assertNull($node->hysteria2_down_mbps);
        $response = $this->get(route('nodes.edit', $node))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//fieldset[@data-node-protocol="hysteria2" and @hidden and @disabled]')->length);
    }

    public function test_an_admin_can_create_update_and_clear_hysteria2_bandwidth_with_audits(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps(['public_address' => 'node.example.com']);

        $this->post(route('nodes.store', $vps), [...$this->payload(), 'hysteria2_up_mbps' => 100, 'hysteria2_down_mbps' => 500])
            ->assertRedirect(route('nodes.edit', Node::sole()))
            ->assertSessionHasNoErrors();

        $node = Node::sole();
        $this->assertSame(100, $node->hysteria2_up_mbps);
        $this->assertSame(500, $node->hysteria2_down_mbps);

        $created = NodeOperation::sole();
        $this->assertSame(100, $created->values_after['hysteria2_up_mbps']);
        $this->assertSame(500, $created->values_after['hysteria2_down_mbps']);
        $changes = app(OperationHistory::class)->changes((object) [
            'type' => 'node', 'values_before' => null, 'values_after' => json_encode($created->values_after),
        ]);
        $this->assertArrayHasKey('Hysteria2 上行带宽（Mbps）', $changes);
        $this->assertArrayHasKey('Hysteria2 下行带宽（Mbps）', $changes);

        $this->get(route('nodes.edit', $node))
            ->assertOk()
            ->assertSee('name="hysteria2_up_mbps"', false)
            ->assertSee('value="100"', false)
            ->assertSee('name="hysteria2_down_mbps"', false)
            ->assertSee('value="500"', false);

        $this->put(route('nodes.update', $node), [...$this->payload(), 'hysteria2_up_mbps' => '', 'hysteria2_down_mbps' => 1000])
            ->assertRedirect(route('nodes.edit', $node))
            ->assertSessionHasNoErrors();
        $this->assertNull($node->fresh()->hysteria2_up_mbps);
        $this->assertSame(1000, $node->fresh()->hysteria2_down_mbps);

        $this->put(route('nodes.update', $node), [...$this->payload(), 'hysteria2_up_mbps' => '', 'hysteria2_down_mbps' => ''])
            ->assertRedirect(route('nodes.edit', $node))
            ->assertSessionHasNoErrors();
        $this->assertNull($node->fresh()->hysteria2_up_mbps);
        $this->assertNull($node->fresh()->hysteria2_down_mbps);
    }

    #[DataProvider('invalidBandwidths')]
    public function test_invalid_hysteria2_bandwidth_values_are_rejected(string $field, mixed $value): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('nodes.store', $this->makeVps()), [...$this->payload(), $field => $value])
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('nodes', 0);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public static function invalidBandwidths(): array
    {
        return [
            'up zero' => ['hysteria2_up_mbps', 0],
            'up negative' => ['hysteria2_up_mbps', -10],
            'up decimal' => ['hysteria2_up_mbps', '10.5'],
            'up too large' => ['hysteria2_up_mbps', 100001],
            'up text' => ['hysteria2_up_mbps', '100 Mbps'],
            'down zero' => ['hysteria2_down_mbps', 0],
            'down negative' => ['hysteria2_down_mbps', -1],
            'down too large' => ['hysteria2_down_mbps', 100001],
        ];
    }

    public function test_api_bootstrap_and_snapshots_bind_the_protocol_and_never_supply_reality_parameters(): void
    {
        $node = $this->createNode();
        $bootstrap = $this->get(route('nodes.api-config', $node))->assertOk()->json();
        $this->assertSame('hysteria2', $bootstrap['panel']['protocol']);
        $this->assertArrayNotHasKey('cert', $bootstrap);
        $this->assertStringNotContainsString($node->tls_certificate_path, $this->get(route('nodes.api-config', $node))->getContent());
        $node->update(['is_active' => true]);
        $negotiation = ['report_protocol' => 'nanmonee-traffic-v1', 'access_protocol' => 'nanmonee-access-v1', 'node_backend_protocol' => 'nanmonee-node-v1', 'node_backend_version' => '0.9.0'];
        $this->postJson('https://localhost/api/node/v1/handshake', array_diff_key($negotiation, ['node_backend_protocol' => true]), $this->headers($node))->assertStatus(409);
        $this->assertNull($node->fresh()->last_seen_at);
        $this->postJson('https://localhost/api/node/v1/handshake', [...$negotiation, 'hysteria2_identity_protocol' => 'other'], $this->headers($node))->assertStatus(409);
        $this->postJson('https://localhost/api/node/v1/handshake', [...$negotiation, 'hysteria2_identity_protocol' => 'nanmonee-hysteria2-identity-v1'], $this->headers($node))->assertOk()
            ->assertJsonPath('authorization.hysteria2_identity_protocol', 'nanmonee-hysteria2-identity-v1');
        $url = 'https://localhost/api/node/v1/config';
        $response = $this->get($url, $this->headers($node))->assertOk()->assertJsonPath('protocol', 'hysteria2')->assertJsonPath('version', 2)
            ->assertJsonPath('cert_config.cert_mode', 'file')->assertJsonPath('server_port', 31445);
        $this->assertArrayNotHasKey('flow', $response->json());
        $this->assertArrayNotHasKey('private_key', $response->json('tls_settings'));
        $this->get($url, [...$this->headers($node), 'If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        $this->assertNotNull($node->fresh()->last_seen_at);
        $node->forceFill(['hysteria2_obfs_password' => 'fixture-salamander'])->save();
        $this->get($url, $this->headers($node))->assertConflict();
        $this->get($url, [...$this->headers($node), 'X-Nanmonee-Hysteria2-Obfs' => 'salamander'])->assertOk()
            ->assertJsonPath('obfs_password', 'fixture-salamander');
        $this->assertNotSame('fixture-salamander', $node->getRawOriginal('hysteria2_obfs_password'));
        $this->assertArrayNotHasKey('hysteria2_obfs_password', $node->toArray());
        $node->update(['is_active' => false]);
        $this->get($url, $this->headers($node))->assertForbidden();
    }

    public function test_both_subscriptions_authenticate_with_the_member_identity_without_exposing_server_files(): void
    {
        $node = $this->createNode();
        $node->update(['is_active' => true]);
        $admin = User::where('is_admin', true)->sole();
        $group = AccessGroup::create(['name' => 'HY2 组', 'is_active' => true]);
        $node->accessGroups()->attach($group);
        $plan = Plan::create(['name' => 'HY2', 'quota_gib' => 1, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $plan->accessGroups()->attach($group);
        $member = User::factory()->create();
        $assignment = MemberAssignment::forceCreate(['user_id' => $member->id, 'plan_id' => $plan->id,
            'upload_bytes' => 0, 'download_bytes' => 0, 'assigned_at' => now()]);
        app(MemberCredentialService::class)->create($admin, $member);
        $credential = $member->fresh()->credential;
        $this->get('https://localhost/api/node/v1/users', $this->headers($node))->assertOk()
            ->assertJsonPath('users.0.uuid', $credential->connection_uuid);
        foreach (['mihomo', 'sing-box'] as $format) {
            $response = $this->get('https://localhost/api/subscriptions/'.$format.'?token='.$credential->subscription_token)->assertOk();
            $response->assertDontSee($node->tls_private_key_path, false)->assertDontSee($node->tls_certificate_path, false)->assertDontSee($node->api_key, false);
            $body = $response->getContent();
            if ($format === 'mihomo') {
                $line = array_values(array_filter(explode("\n", $body), fn ($line) => str_starts_with($line, 'proxies: ')))[0];
                $proxy = json_decode(substr($line, 9), true, flags: JSON_THROW_ON_ERROR)[0];
                $this->assertFalse($proxy['skip-cert-verify']);
                $this->assertSame('node.example.com', $proxy['sni']);
            } else {
                $proxy = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['outbounds'][1];
                $this->assertSame(['enabled' => true, 'server_name' => 'node.example.com'], $proxy['tls']);
            }
            $this->assertSame('hysteria2', $proxy['type']);
            $this->assertSame($credential->connection_uuid, $proxy['password']);
            $this->assertArrayNotHasKey('flow', $proxy);
            $this->assertArrayNotHasKey('uuid', $proxy);
        }
        $node->forceFill([
            'hysteria2_ports' => '50001-54999',
            'hysteria2_obfs_password' => 'fixture-salamander',
            'hysteria2_up_mbps' => 100,
            'hysteria2_down_mbps' => 500,
        ])->save();
        $subscription = 'https://localhost/api/subscriptions/';
        $token = '?token='.$credential->subscription_token;
        $this->get($subscription.'mihomo'.$token)->assertOk()
            ->assertSee('"ports":"50001-54999"', false)
            ->assertSee('"obfs":"salamander","obfs-password":"fixture-salamander"', false)
            ->assertSee('"up":"100 Mbps","down":"500 Mbps"', false);
        $this->get($subscription.'sing-box'.$token)->assertOk()
            ->assertJsonPath('outbounds.1.server_ports', ['50001:54999'])
            ->assertJsonPath('outbounds.1.obfs', ['type' => 'salamander', 'password' => 'fixture-salamander'])
            ->assertJsonPath('outbounds.1.up_mbps', 100)
            ->assertJsonPath('outbounds.1.down_mbps', 500);
        $this->get($subscription.'qx'.$token)->assertOk()
            ->assertSee('port-hopping=50001-54999, salamander-password=fixture-salamander, download-bandwidth=500', false);
        $node->forceFill(['hysteria2_up_mbps' => null, 'hysteria2_down_mbps' => null])->save();
        $this->get($subscription.'mihomo'.$token)->assertOk()
            ->assertDontSee('"up":', false)
            ->assertDontSee('"down":', false);
        $singBoxCleared = $this->get($subscription.'sing-box'.$token)->assertOk()->json('outbounds.1');
        $this->assertArrayNotHasKey('up_mbps', $singBoxCleared);
        $this->assertArrayNotHasKey('down_mbps', $singBoxCleared);
        $this->get($subscription.'qx'.$token)->assertOk()->assertDontSee('download-bandwidth=', false);
        $this->signIn($member)->get(route('subscription.show'))->assertOk()->assertSee('订阅可用');
        $report = ['protocol' => 'nanmonee-traffic-v1', 'batch_id' => str_repeat('c', 32), 'sampled_from' => now()->timestamp,
            'sampled_to' => now()->timestamp, 'traffic' => [$member->id => [10, 20]]];
        $this->postJson('https://localhost/api/node/v1/report', $report, $this->headers($node))->assertOk();
        $this->postJson('https://localhost/api/node/v1/report', $report, $this->headers($node))->assertOk();
        $this->assertSame(10, $assignment->fresh()->upload_bytes);
        $this->assertSame(20, $assignment->fresh()->download_bytes);
        $plan->update(['quota_gib' => 0]);
        $this->get('https://localhost/api/node/v1/users', $this->headers($node))->assertOk()->assertExactJson(['users' => []]);
        $this->get('https://localhost/api/subscriptions/sing-box?token='.$credential->subscription_token)->assertForbidden();
    }
}
