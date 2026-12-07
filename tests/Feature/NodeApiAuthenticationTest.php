<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\User;
use App\Models\Vps;
use App\NodeApi\AuthenticateNode;
use App\NodeApi\BootstrapConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class NodeApiAuthenticationTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    private int $nextPort = 31443;

    private function node(): Node
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps(['public_address' => 'node.example.com']);
        $this->post(route('nodes.store', $vps), [
            'name' => 'API 验收节点', 'protocol' => 'vless',
            'port' => $this->nextPort++, 'server_name' => 'www.microsoft.com',
            'handshake_address' => 'www.microsoft.com', 'handshake_port' => 443, 'sort_order' => 0,
            'api_key' => 'injected', 'api_key_hash' => 'injected', 'api_key_version' => 99,
        ])->assertRedirect();
        $node = Node::latest('id')->first();
        $node->forceFill(['is_active' => true])->save();

        return $node->fresh();
    }

    private function headers(Node $node, array $overrides = []): array
    {
        return [
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
            ...$overrides,
        ];
    }

    private function handshake(Node $node, array $payload = [], array $headers = [])
    {
        return $this->postJson('https://localhost/api/node/v1/handshake', [
            'report_protocol' => 'nanmonee-traffic-v1', 'access_protocol' => 'nanmonee-access-v1',
            'node_backend_protocol' => 'nanmonee-node-v1', 'node_backend_version' => '0.9.0', ...$payload,
        ], [...$this->headers($node), ...$headers]);
    }

    private function apiGet(string $path, Node $node, array $headers = [])
    {
        return $this->get('https://localhost'.$path, ['Accept' => 'application/json', ...$this->headers($node), ...$headers]);
    }

    public function test_handshake_requires_the_explicit_connection_revocation_protocol(): void
    {
        $node = $this->node();
        foreach ([null, '', 'nanmonee-access-v2', 1, true, ['nanmonee-access-v1']] as $protocol) {
            $this->handshake($node, ['access_protocol' => $protocol])->assertStatus(409);
        }
        $this->postJson('https://localhost/api/node/v1/handshake', ['report_protocol' => 'nanmonee-traffic-v1'], $this->headers($node))->assertStatus(409);
        $this->handshake($node)->assertOk()->assertJsonPath('authorization.protocol', 'nanmonee-access-v1');
    }

    public function test_generated_keys_are_independent_encrypted_hidden_and_only_exported_to_admins(): void
    {
        $first = $this->node();
        $second = $this->node();
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $first->api_key);
        $this->assertNotSame('injected', $first->api_key);
        $this->assertNotSame($first->api_key, $second->api_key);
        $this->assertSame(1, $first->api_key_version);
        $this->assertSame(hash('sha256', $first->api_key), $first->api_key_hash);
        $this->assertSame($first->api_key, Crypt::decryptString($first->getRawOriginal('api_key')));
        $this->assertSecretsAbsent($first, $first->toJson());
        $this->assertSecretsAbsent($first, NodeOperation::where('node_id', $first->id)->sole()->toJson());
        $this->assertSecretsAbsent($first, $this->get(route('nodes.edit', $first))->assertOk()->getContent());
        config(['app.url' => 'https://panel.example.test']);
        $response = $this->get(route('nodes.api-config', $first))->assertOk()->assertJsonPath('panel.token', $first->api_key)
            ->assertJsonPath('panel.node_id', $first->id)->assertJsonPath('panel.protocol', 'vless')
            ->assertJsonPath('panel.url', 'https://panel.example.test')->assertJsonPath('agent.kernel', 'singbox')
            ->assertJsonPath('agent.backend_protocol', 'nanmonee-node-v1')->assertJsonPath('traffic.data_dir', BootstrapConfig::dataDir($first));
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee($first->reality_private_key)->assertDontSee($first->reality_short_id);
    }

    #[DataProvider('bootstrapPanelUrls')]
    public function test_bootstrap_attachment_bytes_preserve_url_slashes_for_the_yaml_parser(string $url): void
    {
        $node = $this->node();
        config(['app.url' => $url]);
        $before = $node->getRawOriginal();
        $operations = NodeOperation::get()->toJson();

        $response = $this->get(route('nodes.api-config', $node))->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Disposition', 'attachment; filename="node-'.$node->id.'-api.json"')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $raw = $response->getContent();
        $this->assertFalse(str_contains($raw, '\\/'), 'The raw attachment must preserve URL slashes.');
        $this->assertTrue(str_contains($raw, '"url":"'.rtrim($url, '/').'"'));
        $response->assertExactJson([
            'panel' => ['url' => rtrim($url, '/'), 'token' => $node->api_key, 'node_id' => $node->id, 'protocol' => 'vless'],
            'agent' => ['backend_protocol' => 'nanmonee-node-v1', 'kernel' => 'singbox'],
            'traffic' => ['data_dir' => BootstrapConfig::dataDir($node)],
        ])->assertDontSee($node->reality_private_key)->assertDontSee($node->reality_short_id);

        $this->head(route('nodes.api-config', $node))->assertOk()
            ->assertHeader('Content-Disposition', $response->headers->get('Content-Disposition'))
            ->assertHeader('Cache-Control', $response->headers->get('Cache-Control'))
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertContent('');
        $this->assertSame($before, $node->fresh()->getRawOriginal());
        $this->assertSame($operations, NodeOperation::get()->toJson());
    }

    public static function bootstrapPanelUrls(): array
    {
        return [
            'domain' => ['https://panel.example.test'],
            'ipv6 port and path' => ['https://[2001:db8::1]:8443/panel/'],
        ];
    }

    public function test_real_handshake_contract_works_without_a_web_session_and_authentication_is_bound_to_one_node(): void
    {
        $node = $this->node();
        $this->app['auth']->forgetGuards();
        $response = $this->handshake($node)->assertOk()->assertExactJson(json_decode(file_get_contents(base_path('tests/Fixtures/xboard-node-v1.13/handshake-response.json')), true));
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->assertSecretsAbsent($node, $response->getContent());

        Route::get('api/_test/identity', fn (Request $request) => response()->json(['node_id' => $request->attributes->get('authenticated_node')->id]))->middleware(AuthenticateNode::class);
        $this->apiGet('/api/_test/identity', $node)->assertOk()->assertExactJson(['node_id' => $node->id]);
        $this->apiGet('/api/node/v1/config', $node)->assertOk();
        $this->apiGet('/api/node/v1/users', $node)->assertOk();
        foreach (['/api/v1/server/UniProxy/config', '/api/v1/server/UniProxy/user', '/api/v2/server/handshake', '/api/v2/server/report'] as $path) {
            $this->apiGet($path, $node)->assertNotFound();
        }
        $this->postJson('https://localhost/api/node/v1/report', [], $this->headers($node))->assertStatus(422);
        $this->assertDatabaseCount('node_operations', 1);
    }

    #[DataProvider('invalidHeaders')]
    public function test_forged_identity_headers_are_rejected_without_echoing_input(array $overrides): void
    {
        $node = $this->node();
        $this->handshake($node, [], $overrides)->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
        $this->get('https://localhost/api/node/v1/config', ['Accept' => 'application/json', ...$this->headers($node), ...$overrides])->assertUnauthorized();
        $this->assertDatabaseCount('node_operations', 1);
    }

    public static function invalidHeaders(): array
    {
        return [
            [['Authorization' => null]], [['Authorization' => 'Bearer ']], [['Authorization' => 'Bearer '.str_repeat('a', 63)]],
            [['Authorization' => 'Bearer '.str_repeat('z', 64)]], [['Authorization' => 'token '.str_repeat('a', 64)]],
            [['X-Nanmonee-Node-Id' => null]], [['X-Nanmonee-Node-Id' => '']], [['X-Nanmonee-Node-Id' => '0']],
            [['X-Nanmonee-Node-Id' => '-1']], [['X-Nanmonee-Node-Id' => '01']], [['X-Nanmonee-Node-Id' => '1e0']],
            [['X-Nanmonee-Node-Id' => '9223372036854775808']],
        ];
    }

    public function test_cross_node_keys_disabled_nodes_and_unregistered_protocols_are_rejected(): void
    {
        $first = $this->node();
        $second = $this->node();
        $this->handshake($first, [], ['X-Nanmonee-Node-Id' => (string) $second->id])->assertUnauthorized();
        $this->handshake($first, [], ['X-Nanmonee-Node-Id' => '999999'])->assertUnauthorized();
        $first->forceFill(['is_active' => false])->save();
        $this->handshake($first)->assertForbidden();
        $first->forceFill(['is_active' => true])->save();
        $this->handshake($first)->assertOk();
        $this->assertCheckViolation($this->assertDatabaseRestricts(
            fn () => DB::table('nodes')->where('id', $first->id)->update(['protocol' => 'unknown_version']),
            'The schema must reject an unknown protocol.',
        ));
        $this->assertSame('vless', $first->fresh()->getRawOriginal('protocol'));
    }

    public function test_credentials_must_use_https_headers_and_json(): void
    {
        $node = $this->node();
        $this->postJson('http://localhost/api/node/v1/handshake', [], $this->headers($node))->assertStatus(400);
        $this->postJson('https://localhost/api/node/v1/handshake?token='.$node->api_key, [], $this->headers($node))->assertUnauthorized();
        $this->post('https://localhost/api/node/v1/handshake', [], $this->headers($node))->assertUnauthorized();
        $this->call('GET', 'https://localhost/api/node/v1/config', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$node->api_key, 'HTTP_X_NANMONEE_NODE_ID' => (string) $node->id], 'body')->assertUnauthorized();
        $this->call('POST', 'https://localhost/api/node/v1/handshake', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$node->api_key, 'HTTP_X_NANMONEE_NODE_ID' => (string) $node->id], '{bad json')->assertUnauthorized();
        $this->postJson('https://localhost/api/node/v1/handshake', [], ['Authorization' => 'Bearer '.$node->api_key])->assertUnauthorized();
    }

    public function test_rotation_revokes_old_keys_immediately_preserves_other_secrets_and_rejects_replays(): void
    {
        $node = $this->node();
        $other = $this->node();
        $before = $node->getRawOriginal();
        $this->put(route('nodes.api-key.update', $node), ['version' => 1, 'confirm_rotation' => 1])->assertRedirect();
        $rotated = $node->fresh();
        $this->assertNotSame($node->api_key, $rotated->api_key);
        $this->assertSame(2, $rotated->api_key_version);
        foreach ($before as $field => $value) {
            if (! in_array($field, ['api_key', 'api_key_hash', 'api_key_version', 'api_key_rotated_at', 'updated_at'])) {
                $this->assertSame($value, $rotated->getRawOriginal($field));
            }
        }
        $this->handshake($node)->assertUnauthorized();
        $this->handshake($rotated)->assertOk();
        $this->handshake($other)->assertOk();
        $afterHandshake = $node->fresh()->getRawOriginal();
        $this->put(route('nodes.api-key.update', $node), ['version' => 1, 'confirm_rotation' => 1])->assertSessionHasErrors('version');
        $this->assertSame($afterHandshake, $node->fresh()->getRawOriginal());
        $operation = NodeOperation::where('node_id', $node->id)->latest('id')->first();
        $this->assertSame('api_key_rotated', $operation->action);
        $this->assertSame(1, $operation->values_before['api_key_version']);
        $this->assertSame(2, $operation->values_after['api_key_version']);
        $this->assertSecretsAbsent($node, $operation->toJson());
        $this->assertSecretsAbsent($rotated, $operation->toJson());
        $this->assertDatabaseCount('node_operations', 3);
    }

    public function test_api_key_audit_failures_roll_back_the_secret_and_version(): void
    {
        $node = $this->node();
        $before = $node->getRawOriginal();
        NodeOperation::creating(fn () => throw new RuntimeException('Audit unavailable'));
        $this->withoutExceptionHandling();
        try {
            $this->put(route('nodes.api-key.update', $node), ['version' => 1, 'confirm_rotation' => 1]);
            $this->fail('Expected atomic audit failure');
        } catch (RuntimeException $e) {
            $this->assertSame('Audit unavailable', $e->getMessage());
        }
        $this->assertSame($before, $node->fresh()->getRawOriginal());
        $this->assertDatabaseCount('node_operations', 1);
    }

    #[DataProvider('restrictedActors')]
    public function test_key_downloads_and_rotations_require_an_active_admin_session(string $state): void
    {
        $node = $this->node();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        if ($state !== 'guest') {
            $viewer = User::factory()->create(['is_admin' => $state !== 'member', 'is_active' => $state !== 'inactive']);
            $this->signIn($viewer);
            if ($state === 'stale') {
                $this->withSession(['auth_version' => $viewer->auth_version + 1]);
            }
        }
        $status = in_array($state, ['guest', 'inactive', 'stale']) ? 401 : 403;
        $this->getJson(route('nodes.api-config', $node))->assertStatus($status);
        if ($state !== 'guest') {
            $this->signIn($viewer);
            if ($state === 'stale') {
                $this->withSession(['auth_version' => $viewer->auth_version + 1]);
            }
        }
        $this->putJson(route('nodes.api-key.update', $node), ['version' => 1, 'confirm_rotation' => 1])->assertStatus($status);
        $this->assertDatabaseCount('node_operations', 1);
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['member'], ['inactive'], ['stale']];
    }

    public function test_debug_errors_and_application_logs_never_include_request_tokens_or_exception_text(): void
    {
        $node = $this->node();
        config(['app.debug' => true]);
        Log::spy();
        Route::get('api/_test/failure', fn () => throw new RuntimeException('secret='.$node->api_key))->middleware(AuthenticateNode::class);
        $response = $this->apiGet('/api/_test/failure', $node)->assertStatus(500)->assertExactJson(['message' => 'Internal Server Error']);
        $this->assertSecretsAbsent($node, $response->getContent());
        Log::shouldHaveReceived('error')->once()->with('Node API request failed', ['exception_type' => RuntimeException::class]);
    }

    public function test_unauthenticated_requests_are_rate_limited_without_creating_sessions(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->postJson('https://localhost/api/node/v1/handshake')->assertUnauthorized();
        }
        $this->postJson('https://localhost/api/node/v1/handshake')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_nodes_on_the_same_ip_can_all_handshake_and_pull_their_snapshots(): void
    {
        $vps = $this->makeVps();
        for ($i = 0; $i < 41; $i++) {
            $node = $this->makeNode(['is_active' => true], $vps);
            $this->handshake($node)->assertOk();
            $this->apiGet('/api/node/v1/config', $node)->assertOk();
            $this->apiGet('/api/node/v1/users', $node)->assertOk();
        }
    }

    public function test_rate_limits_use_verified_node_identity_and_share_one_budget_across_endpoints(): void
    {
        $vps = $this->makeVps();
        $first = $this->makeNode(['is_active' => true], $vps);
        $second = $this->makeNode(['is_active' => true], $vps);
        for ($i = 0; $i < 119; $i++) {
            $this->handshake($first, [], ['X-Nanmonee-Node-Id' => (string) $second->id])->assertUnauthorized();
        }
        for ($i = 0; $i < 40; $i++) {
            $this->handshake($second)->assertOk();
            $this->apiGet('/api/node/v1/config', $second)->assertOk();
            $this->apiGet('/api/node/v1/users', $second)->assertOk();
        }
        $this->postJson('https://localhost/api/node/v1/report', [], $this->headers($second))->assertStatus(429)->assertHeader('Retry-After');
        $this->handshake($first)->assertOk();
    }

    private function assertSecretsAbsent(Node $node, string $content): void
    {
        foreach (['api_key', 'api_key_hash'] as $field) {
            $this->assertStringNotContainsString('"'.$field.'"', $content);
            $this->assertStringNotContainsString($node->$field, $content);
            $this->assertStringNotContainsString($node->getRawOriginal($field), $content);
        }
    }
}
