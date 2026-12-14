<?php

namespace Tests\Feature;

use App\Jobs\RefreshVpsNetwork;
use App\Models\AdminMcpToken;
use App\Models\User;
use App\Models\Vps;
use App\Services\VpsUnlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpVpsTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true, 'app.url' => 'https://panel.example']);
    }

    public function test_vps_edits_use_web_validation_and_disabling_cascades_once(): void
    {
        $admin = User::factory()->admin()->create();
        [$read] = $this->issueMcpToken($admin);
        [$write] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $create = ['name' => '测试 VPS', 'public_address' => 'Node.TEST.Example', 'mobile_route' => 'CN2 GIA', 'egress_mbps' => 1000, 'idempotency_key' => 'create'];
        $this->mcpTool($read, 'vps_create', $create)->assertBadRequest()->assertJsonPath('error.code', -32602);
        $vps = Vps::findOrFail($this->mcpTool($write, 'vps_create', $create)->assertOk()
            ->json('result.structuredContent.vps_id'));
        $this->assertSame('node.test.example', $vps->public_address);
        $first = $this->makeNode(['is_active' => true], $vps);
        $second = $this->makeNode(['is_active' => true, 'connect_address' => 'override.example'], $vps);
        $third = $this->makeNode([], $vps);

        $this->mcpTool($read, 'vps_get', ['vps_id' => $vps->id])->assertOk()
            ->assertJsonPath('result.structuredContent.mobile_route', 'CN2 GIA')->assertJsonPath('result.structuredContent.egress_mbps', 1000)
            ->assertJsonPath('result.structuredContent.active_nodes_count', 2)
            ->assertJsonPath('result.structuredContent.nodes.1.connection_address', 'override.example')
            ->assertDontSee($first->api_key)->assertDontSee($first->reality_private_key);
        $disable = ['vps_id' => $vps->id, 'is_active' => false, 'idempotency_key' => 'disable'];
        $enabled = $this->mcpTool($write, 'vps_status_set', $disable)->assertOk()
            ->assertJsonPath('result.structuredContent.disabled_nodes', 2)
            ->assertJsonPath('result.structuredContent.total_nodes', 3);
        $this->mcpTool($write, 'vps_status_set', $disable)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $enabled->json('result.structuredContent.call_id'));
        $this->assertDatabaseCount('node_operations', 2);
        $this->mcpTool($read, 'vps_list', ['status' => 'inactive'])->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.id', $vps->id);

        $this->signIn($admin)->patch(route('vps.status', $vps), ['is_active' => true])->assertRedirect();
        foreach ([$first, $second, $third] as $node) {
            $this->assertFalse($node->fresh()->is_active);
        }
        $vps->update(['country_code' => 'JP']);
        $this->mcpTool($write, 'vps_update', [
            ...$create, 'vps_id' => $vps->id, 'public_address' => 'Updated.Example', 'idempotency_key' => 'update',
        ])->assertOk()->assertJsonPath('result.structuredContent.affected_inherited_nodes', 2);
        $this->assertSame('JP', $vps->fresh()->country_code);
        $this->assertSame('updated.example', $first->fresh()->connectionAddress());
        $this->assertSame('override.example', $second->fresh()->connectionAddress());
    }

    public function test_network_refresh_shares_web_cooldown_and_probe_is_delivered_as_a_scoped_attachment(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        [$manage] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        [$secret] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::SENSITIVE]);
        $vps = $this->makeVps();
        $args = ['vps_id' => $vps->id, 'idempotency_key' => 'refresh'];
        $this->mcpTool($manage, 'vps_network_refresh', $args)->assertOk()->assertJsonPath('result.structuredContent.status', 'queued');
        $this->mcpTool($manage, 'vps_network_refresh', $args)->assertOk()->assertJsonPath('result.structuredContent.status', 'queued');
        $this->signIn($admin)->post(route('vps.network.refresh', $vps))
            ->assertSessionHas('status', '刚提交过查询，请在 5 分钟后重试。');
        Queue::assertPushed(RefreshVpsNetwork::class, 1);

        $this->mcpTool($manage, 'vps_network_script', $args, secure: true)->assertBadRequest()->assertJsonPath('error.code', -32602);
        $result = $this->mcpTool($secret, 'vps_network_script', $args, secure: true)->assertOk()
            ->assertJsonPath('result.isError', false);
        $uri = $result->json('result.structuredContent.attachment.uri');
        $this->mcpTool($secret, 'vps_network_script', $args, secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.attachment.uri', $uri);
        $this->assertDatabaseCount('vps_operations', 1);
        $script = $this->mcpTool($secret, 'attachment_get', ['uri' => $uri], secure: true)->assertOk()
            ->json('result.structuredContent.contents');
        $this->assertSame(1, preg_match('/^CONFIG = "([^"]+)"$/m', $script, $matches));
        $config = json_decode(base64_decode($matches[1], true), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(hash('sha256', $config['token']), $vps->fresh()->network_probe_token_hash);
        $result->assertDontSee($config['token']);
        $this->assertStringNotContainsString($config['token'], DB::table('admin_mcp_calls')->get()->toJson());

        $report = [
            'sampled_at' => now()->timestamp, 'egress_ip' => '8.8.8.8',
            'carriers' => array_map(fn (string $target): array => ['target' => $target, 'rtt_ms' => 11, 'loss' => 0, 'hops' => []], $config['targets']),
        ];
        $this->postJson($config['url'], $report, ['Authorization' => 'Bearer '.$config['token']])->assertNoContent();
        $this->mcpTool($manage, 'vps_network_get', ['vps_id' => $vps->id])->assertOk()
            ->assertJsonPath('result.structuredContent.measurement.egress_ip', '8.8.8.8')->assertDontSee($config['token']);
    }

    public function test_unlock_uses_the_machine_poll_and_report_for_the_requested_vps(): void
    {
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $vps = $this->makeVps();
        $node = $this->makeNode(['is_active' => true, 'unlock_protocol' => VpsUnlock::PROTOCOL, 'last_seen_at' => now()], $vps);
        $args = ['vps_id' => $vps->id, 'idempotency_key' => 'unlock'];
        $this->mcpTool($token, 'vps_unlock_refresh', $args)->assertOk()->assertJsonPath('result.structuredContent.status', 'queued');
        $this->mcpTool($token, 'vps_unlock_refresh', $args)->assertOk()->assertJsonPath('result.structuredContent.status', 'queued');
        $this->mcpTool($token, 'vps_unlock_refresh', [...$args, 'idempotency_key' => 'cooldown'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'rate_limited');
        $this->assertDatabaseCount('vps_operations', 1);

        $headers = [
            'Accept' => 'application/json', 'Authorization' => 'Bearer '.$node->api_key, 'X-Nanmonee-Node-Id' => (string) $node->id,
            'X-Nanmonee-Unlock-Protocol' => VpsUnlock::PROTOCOL,
        ];
        $this->get('https://localhost/api/node/v1/unlock', $headers)->assertOk()->assertJsonPath('should_run', true)
            ->assertJsonPath('task_id', 'req:'.$vps->fresh()->unlock_check_requested_at->timestamp);
        $this->postJson('https://localhost/api/node/v1/unlock', [
            'protocol' => VpsUnlock::PROTOCOL, 'agent_version' => '0.19.2', 'sampled_at' => now()->addSeconds(2)->timestamp,
            'egress_ipv4' => '1.1.1.1', 'egress_ipv6' => null,
            'services' => ['google' => ['ipv4' => ['status' => 'restricted', 'region' => 'CN'], 'ipv6' => null]],
        ], $headers)->assertOk()->assertJsonPath('accepted', true);
        $this->mcpTool($token, 'vps_unlock_get', ['vps_id' => $vps->id])->assertOk()
            ->assertJsonPath('result.structuredContent.pending', false)
            ->assertJsonPath('result.structuredContent.reported_by_node_id', $node->id)
            ->assertJsonPath('result.structuredContent.services.google.ipv4.region', 'CN');
    }
}
