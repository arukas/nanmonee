<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\NodeRelease;
use App\Models\User;
use App\Models\Vps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpUpgradeTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true, 'app.url' => 'https://panel.example']);
    }

    public function test_machine_reports_and_cancellation_match_the_original_request_across_replacements(): void
    {
        $admin = User::factory()->admin()->create();
        [$manage] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS]);
        $key = bin2hex(random_bytes(32));
        $vps = $this->makeVps(['updater_token_hash' => hash('sha256', $key)]);
        $live = $this->makeNode(['is_active' => true], $vps);
        $this->makeNode(['is_active' => false], $vps);
        $release = $this->release('0.19.2');
        $next = $this->release('0.19.3');
        $target = ['vps_id' => $vps->id];
        $args = [...$target, 'node_release_id' => $release->id, 'idempotency_key' => 'first'];

        $this->mcpTool($manage, 'vps_upgrade_request', $args)->assertBadRequest();
        $accepted = $this->mcpTool($token, 'vps_upgrade_request', $args)->assertOk()
            ->assertJsonPath('result.structuredContent.status', 'accepted');
        $id = $accepted->json('result.structuredContent.upgrade_request_id');
        $this->mcpTool($token, 'vps_upgrade_request', $args)->assertOk()->assertJsonPath('result.structuredContent.upgrade_request_id', $id);
        $this->assertDatabaseCount('vps_operations', 1);
        $request = [...$target, 'upgrade_request_id' => $id];
        $this->mcpTool($manage, 'vps_upgrade_get', $request)->assertOk()->assertJsonPath('result.structuredContent.status', 'pending');
        $this->poll($vps, $key)->assertOk()->assertJsonPath('request_id', $id)
            ->assertJsonPath('restart_units', ['nanmonee-node@'.$live->id.'.service']);
        $failure = 'raw-result-with-test-secret';
        $this->poll($vps, $key, ['request_id' => $id, 'outcome' => 'failed', 'error' => $failure])->assertOk()
            ->assertJsonPath('reason', 'retry');
        $this->mcpTool($manage, 'vps_upgrade_get', $request)->assertOk()->assertJsonPath('result.structuredContent.status', 'failed')->assertDontSee($failure);
        $this->poll($vps, $key, ['request_id' => $id, 'outcome' => 'succeeded', 'installed_version' => '0.19.2'])->assertOk()->assertJsonPath('reason', 'completed');
        $this->mcpTool($manage, 'vps_upgrade_get', $request)->assertOk()->assertJsonPath('result.structuredContent.status', 'succeeded');
        $this->signIn($admin)->get(route('vps.show', $vps))->assertOk()->assertSee($id);

        $this->travel(61)->seconds();
        $second = $this->mcpTool($token, 'vps_upgrade_request', [...$args, 'node_release_id' => $next->id, 'idempotency_key' => 'second'])
            ->assertOk()->json('result.structuredContent.upgrade_request_id');
        $this->mcpTool($manage, 'vps_upgrade_get', $request)->assertOk()
            ->assertJsonPath('result.structuredContent.status', 'replaced')
            ->assertJsonPath('result.structuredContent.reported_outcome', 'succeeded')
            ->assertJsonPath('result.structuredContent.node_release_id', $release->id);
        $this->poll($vps, $key, ['request_id' => $id, 'outcome' => 'failed', 'error' => $failure])->assertOk()
            ->assertJsonPath('request_id', $second)->assertJsonPath('reason', 'requested');
        $this->signIn($admin)->post(route('vps.upgrade.cancel', $vps), ['upgrade_request_id' => $id])->assertConflict();
        $this->mcpTool($token, 'vps_upgrade_cancel', [...$request, 'idempotency_key' => 'stale-cancel'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');
        $cancel = [...$target, 'upgrade_request_id' => $second, 'idempotency_key' => 'cancel'];
        $cancelled = $this->mcpTool($token, 'vps_upgrade_cancel', $cancel)->assertOk()
            ->assertJsonPath('result.structuredContent.status', 'cancelled');
        $this->mcpTool($token, 'vps_upgrade_cancel', $cancel)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $cancelled->json('result.structuredContent.call_id'));
        $this->mcpTool($manage, 'vps_upgrade_get', [...$target, 'upgrade_request_id' => $second])->assertOk()
            ->assertJsonPath('result.structuredContent.status', 'cancelled')
            ->assertJsonPath('result.structuredContent.reported_outcome', null);
        $this->poll($vps, $key, ['request_id' => $second, 'outcome' => 'succeeded'])->assertOk()->assertJsonPath('reason', 'no_request');
        $this->assertNull($vps->fresh()->upgrade_outcome);
    }

    public function test_the_updater_script_requires_the_three_scopes_and_rotates_only_once_for_a_replay(): void
    {
        $admin = User::factory()->admin()->create();
        [$ops] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS]);
        [$sensitive] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::SENSITIVE, AdminMcpToken::OPERATIONS]);
        $vps = $this->makeVps();
        $args = ['vps_id' => $vps->id, 'idempotency_key' => 'issue'];
        $this->mcpTool($ops, 'vps_updater_script', $args, secure: true)->assertBadRequest();
        $this->mcpTool($sensitive, 'vps_updater_script', [...$args, 'idempotency_key' => 'insecure'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'forbidden');

        $issued = $this->mcpTool($sensitive, 'vps_updater_script', $args, secure: true)->assertOk();
        $uri = $issued->json('result.structuredContent.attachment.uri');
        $this->mcpTool($sensitive, 'vps_updater_script', $args, secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.attachment.uri', $uri);
        $this->assertDatabaseCount('vps_operations', 1);
        $contents = $this->mcpTool($sensitive, 'attachment_get', ['uri' => $uri], secure: true)->assertOk()->json('result.structuredContent.contents');
        $this->assertSame(1, preg_match('/^TOKEN=([a-f0-9]{64})$/m', $contents, $matches));
        $key = $matches[1];
        $this->assertSame(hash('sha256', $key), $vps->fresh()->updater_token_hash);
        $issued->assertDontSee($key);
        $this->assertStringNotContainsString($key, DB::table('admin_mcp_calls')->get()->toJson());
        $this->poll($vps, $key)->assertOk();
        $this->signIn($admin)->post(route('vps.updater.install', $vps))->assertOk();
        $this->poll($vps, $key)->assertUnauthorized();
    }

    public function test_unknown_or_expired_requests_cannot_be_used_to_find_an_unrelated_result(): void
    {
        [$token] = $this->issueMcpToken(User::factory()->admin()->create());
        $id = (string) Str::uuid();
        $vps = $this->makeVps([
            'upgrade_request_id' => $id,
            'upgrade_requested_at' => now()->subHours(2),
        ]);
        $this->mcpTool($token, 'vps_upgrade_get', ['vps_id' => $vps->id, 'upgrade_request_id' => strtoupper($id)])
            ->assertOk()->assertJsonPath('result.structuredContent.status', 'unknown')->assertJsonPath('result.structuredContent.reason', 'expired');
        $other = $this->makeVps(['public_address' => 'other.example.test']);
        $this->mcpTool($token, 'vps_upgrade_get', ['vps_id' => $other->id, 'upgrade_request_id' => $id])
            ->assertOk()->assertJsonPath('result.structuredContent.status', 'unknown')->assertJsonMissingPath('result.structuredContent.reported_outcome');
    }

    private function release(string $version): NodeRelease
    {
        return NodeRelease::create([
            'version' => $version, 'download_base' => 'https://releases.example.test/'.$version,
            'node_sha256' => str_repeat('a', 64), 'updater_sha256' => str_repeat('b', 64), 'nodectl_sha256' => str_repeat('c', 64), 'is_active' => true,
        ]);
    }

    private function poll(Vps $vps, string $key, ?array $result = null): TestResponse
    {
        return $this->postJson('https://localhost/api/vps/updater/v1/check', [
            'updater_version' => '0.19.2', 'current_version' => null, 'current_release' => null, 'result' => $result,
        ], ['Authorization' => 'Bearer '.$key, 'X-Nanmonee-Vps-Id' => (string) $vps->id]);
    }
}
