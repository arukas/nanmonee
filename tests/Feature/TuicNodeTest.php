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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TuicNodeTest extends TestCase
{
    use RefreshDatabase;

    private function payload(): array
    {
        return [
            'name' => 'TUIC 测试节点', 'protocol' => NodeProtocol::Tuic->value, 'port' => 31447, 'server_name' => 'node.example.com',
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

    public function test_tuic_management_requires_only_its_parameters_and_keeps_protocol_and_credentials_stable(): void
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
        $this->assertSame(NodeProtocol::Tuic, $node->fresh()->protocol);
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

    public function test_api_bootstrap_and_snapshots_bind_the_protocol_and_never_supply_reality_parameters(): void
    {
        $node = $this->createNode();
        $bootstrap = $this->get(route('nodes.api-config', $node))->assertOk()->json();
        $this->assertSame('tuic', $bootstrap['panel']['protocol']);
        $this->assertArrayNotHasKey('cert', $bootstrap);
        $this->assertStringNotContainsString($node->tls_certificate_path, $this->get(route('nodes.api-config', $node))->getContent());
        $node->update(['is_active' => true]);
        $negotiation = ['report_protocol' => 'nanmonee-traffic-v1', 'access_protocol' => 'nanmonee-access-v1', 'node_backend_protocol' => 'nanmonee-node-v1', 'node_backend_version' => '0.9.0'];
        $this->postJson('https://localhost/api/node/v1/handshake', array_diff_key($negotiation, ['node_backend_protocol' => true]), $this->headers($node))->assertStatus(409);
        $this->assertNull($node->fresh()->last_seen_at);
        $this->postJson('https://localhost/api/node/v1/handshake', [...$negotiation, 'tuic_identity_protocol' => 'other'], $this->headers($node))->assertStatus(409);
        $this->postJson('https://localhost/api/node/v1/handshake', [...$negotiation, 'tuic_identity_protocol' => 'nanmonee-tuic-identity-v1'], $this->headers($node))->assertOk()
            ->assertJsonPath('authorization.tuic_identity_protocol', 'nanmonee-tuic-identity-v1');
        $url = 'https://localhost/api/node/v1/config';
        $response = $this->get($url, $this->headers($node))->assertOk()->assertJsonPath('protocol', 'tuic')
            ->assertJsonPath('cert_config.cert_mode', 'file')->assertJsonPath('server_port', 31447);
        $this->assertArrayNotHasKey('flow', $response->json());
        $this->assertSame(2, $response->json('version'));
        $this->assertArrayNotHasKey('private_key', $response->json('tls_settings'));
        $this->get($url, [...$this->headers($node), 'If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        $this->assertNotNull($node->fresh()->last_seen_at);
        $node->update(['is_active' => false]);
        $this->get($url, $this->headers($node))->assertForbidden();
    }

    public function test_both_subscriptions_authenticate_with_the_member_identity_without_exposing_server_files(): void
    {
        $node = $this->createNode();
        $node->update(['is_active' => true]);
        $admin = User::where('is_admin', true)->sole();
        $group = AccessGroup::create(['name' => 'TUIC 组', 'is_active' => true]);
        $node->accessGroups()->attach($group);
        $plan = Plan::create(['name' => 'TUIC', 'quota_gib' => 1, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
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
                $this->assertTrue($proxy['udp']);
                $this->assertFalse($proxy['skip-cert-verify']);
                $this->assertSame('node.example.com', $proxy['sni']);
                $this->assertSame(['h3'], $proxy['alpn']);
                $this->assertSame('native', $proxy['udp-relay-mode']);
                $this->assertSame('cubic', $proxy['congestion-controller']);
                $this->assertFalse($proxy['reduce-rtt']);
            } else {
                $proxy = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['outbounds'][1];
                $this->assertSame(['enabled' => true, 'server_name' => 'node.example.com', 'alpn' => ['h3']], $proxy['tls']);
                $this->assertSame('native', $proxy['udp_relay_mode']);
                $this->assertSame('cubic', $proxy['congestion_control']);
                $this->assertFalse($proxy['zero_rtt_handshake']);
            }
            $this->assertSame('tuic', $proxy['type']);
            $this->assertSame($credential->connection_uuid, $proxy['password']);
            $this->assertArrayNotHasKey('flow', $proxy);
            $this->assertSame($credential->connection_uuid, $proxy['uuid']);
            $this->assertArrayNotHasKey('token', $proxy);
        }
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

    public function test_n1_schema_rollback_refuses_and_preserves_data(): void
    {
        $node = $this->createNode();
        $migration = require database_path('migrations/2026_11_04_100002_restructure_nodes_for_vps.php');
        try {
            $migration->down();
            $this->fail('N1 rollback must refuse a populated schema.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('destructive', strtolower($exception->getMessage()));
        }
        $this->assertTrue(Schema::hasColumns('nodes', ['tls_certificate_path', 'tls_private_key_path', 'protocol', 'vps_id']));
        $this->assertSame($node->tls_private_key_path, $node->fresh()->tls_private_key_path);
        $this->assertDatabaseCount('nodes', 1);
    }
}
