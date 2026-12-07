<?php

namespace Tests\Feature;

use App\Models\AccessGroup;
use App\Models\AdminMcpToken;
use App\Models\Node;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpNodeTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true, 'app.url' => 'https://panel.example']);
    }

    #[DataProvider('protocols')]
    public function test_node_create_and_edit_reuse_protocol_validation_and_access_groups(string $protocol, array $protocolFields): void
    {
        $admin = User::factory()->admin()->create();
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $vps = $this->makeVps();
        $group = AccessGroup::create(['name' => '独立访问组', 'is_active' => true]);
        $options = $this->mcpTool($token, 'node_create_options', ['vps_id' => $vps->id])->assertOk();
        $options->assertJsonPath('result.structuredContent.vps.0.id', $vps->id)
            ->assertJsonPath('result.structuredContent.access_groups.0.id', $group->id)
            ->assertJsonCount(4, 'result.structuredContent.protocols');

        $fields = [
            'name' => '新节点', 'protocol' => $protocol, 'port' => 25430, 'server_name' => 'Node.Example.Com',
            'sort_order' => 3, 'traffic_multiplier' => 1.25, 'access_group_ids' => [$group->id], ...$protocolFields,
        ];
        $nodeId = $this->mcpTool($token, 'node_create', [...$fields, 'vps_id' => $vps->id, 'idempotency_key' => 'create'])
            ->assertOk()->assertJsonPath('result.structuredContent.is_active', false)
            ->assertJsonPath('result.structuredContent.api_key_version', 1)->json('result.structuredContent.node_id');
        $node = Node::findOrFail($nodeId);
        $this->assertSame($protocol, $node->protocol->value);
        $this->assertSame('node.example.com', $node->server_name);
        $this->assertSame([$group->id], $node->accessGroups->modelKeys());
        $this->mcpTool($token, 'node_create', [...$fields, 'vps_id' => $vps->id, 'idempotency_key' => 'duplicate-port'])
            ->assertOk()->assertJsonPath('result.structuredContent.fields', ['port']);
        $this->mcpTool($token, 'node_update', [...$fields, 'protocol' => $protocol === 'vless' ? 'anytls' : 'vless', 'node_id' => $nodeId, 'idempotency_key' => 'switch'])
            ->assertOk()->assertJsonPath('result.structuredContent.fields.0', 'protocol');
        $this->signIn($admin)->put(route('nodes.update', $node), [...$fields, 'name' => '网页更新'])
            ->assertRedirect(route('nodes.edit', $node));
        $this->mcpTool($token, 'node_get', ['node_id' => $nodeId])->assertOk()
            ->assertJsonPath('result.structuredContent.name', '网页更新')
            ->assertJsonPath('result.structuredContent.traffic_multiplier', '1.25')
            ->assertJsonPath('result.structuredContent.connect_address', null)
            ->assertDontSee($node->api_key);
        $this->mcpTool($token, 'nodes_list', ['status' => 'inactive', 'vps_id' => $vps->id])->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.id', $nodeId);
    }

    public static function protocols(): array
    {
        $tls = ['tls_certificate_path' => '/etc/test/fullchain.pem', 'tls_private_key_path' => '/etc/test/privkey.pem'];

        return [
            'VLESS Reality' => ['vless', ['handshake_address' => 'node.example.com', 'handshake_port' => 443]],
            'Hysteria2' => ['hysteria2', [...$tls, 'hysteria2_ports' => '50000-50100', 'hysteria2_up_mbps' => 120]],
            'AnyTLS' => ['anytls', $tls],
            'TUIC' => ['tuic', $tls],
        ];
    }

    public function test_rotation_confirms_the_original_version_and_attachments_reuse_the_web_exports(): void
    {
        $admin = User::factory()->admin()->create();
        [$manage] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        [$sensitive] = $this->issueMcpToken($admin, [AdminMcpToken::SENSITIVE]);
        $node = $this->makeNode(['is_active' => true]);
        $args = ['node_id' => $node->id, 'version' => 1, 'confirm_rotation' => true, 'idempotency_key' => 'rotate'];
        $target = ['node_id' => $node->id];
        $this->mcpTool($manage, 'node_deploy_get', $target)->assertOk()
            ->assertJsonPath('result.structuredContent.config_path', '/etc/nanmonee-node/nodes/'.$node->id.'.json')->assertDontSee($node->api_key);
        $this->mcpTool($manage, 'node_api_config_get', $target, secure: true)->assertBadRequest();
        $this->mcpTool($sensitive, 'node_api_key_rotate', $args, secure: true)->assertBadRequest();
        $this->mcpTool($manage, 'node_api_key_rotate', $args)->assertOk()->assertJsonPath('result.structuredContent.api_key_version', 2);
        $this->mcpTool($manage, 'node_api_key_rotate', $args)->assertOk()->assertJsonPath('result.structuredContent.api_key_version', 2);
        $this->mcpTool($manage, 'node_api_key_rotate', [...$args, 'idempotency_key' => 'version-conflict'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');
        $this->assertDatabaseCount('node_operations', 1);

        $issue = $this->mcpTool($sensitive, 'node_api_config_get', $target, secure: true)->assertOk();
        $fresh = $node->fresh();
        $issue->assertDontSee($fresh->api_key);
        $uri = $issue->json('result.structuredContent.attachment.uri');
        $contents = $this->mcpTool($sensitive, 'attachment_get', ['uri' => $uri], secure: true)->assertOk()->json('result.structuredContent.contents');
        $this->assertJsonStringEqualsJsonString(
            $this->signIn($admin)->get(route('nodes.api-config', $node))->assertOk()->getContent(),
            $contents
        );
        $this->assertStringNotContainsString($node->reality_private_key, $contents);
        $this->assertStringNotContainsString($fresh->api_key, DB::table('admin_mcp_calls')->get()->toJson());
        $scriptUri = $this->mcpTool($sensitive, 'node_install_script', $target, secure: true)->assertOk()->json('result.structuredContent.attachment.uri');
        $script = $this->mcpTool($sensitive, 'attachment_get', ['uri' => $scriptUri], secure: true)->assertOk()->json('result.structuredContent.contents');
        $this->assertSame($this->signIn($admin)->get(route('nodes.install', $node))->assertOk()->getContent(), $script);

        $machine = 'https://localhost/api/node/v1/config';
        $headers = ['Accept' => 'application/json', 'X-Nanmonee-Node-Id' => (string) $node->id];
        $this->get($machine, [...$headers, 'Authorization' => 'Bearer '.$node->api_key])->assertUnauthorized();
        $this->get($machine, [...$headers, 'Authorization' => 'Bearer '.$fresh->api_key])->assertOk();
        $this->mcpTool($manage, 'node_status_set', [...$target, 'is_active' => false, 'idempotency_key' => 'disable'])->assertOk()
            ->assertJsonPath('result.structuredContent.is_active', false);
        $this->get($machine, [...$headers, 'Authorization' => 'Bearer '.$fresh->api_key])->assertForbidden();
    }
}
