<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpMemberTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_managed_member_issuance_and_changes_reuse_web_rules_and_audit(): void
    {
        $admin = User::factory()->admin()->create();
        [$bearer] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $password = 'member-initial-password';
        $input = ['name' => '测试成员', 'username' => 'member_one', 'password' => $password, 'password_confirmation' => $password, 'idempotency_key' => 'new-member'];
        $first = $this->mcpTool($bearer, 'member_create', $input)->assertOk()->assertJsonPath('result.isError', false)->assertDontSee($password);
        $id = $first->json('result.structuredContent.member_id');
        $this->mcpTool($bearer, 'member_create', $input)->assertOk()->assertJsonPath('result.structuredContent.call_id', $first->json('result.structuredContent.call_id'));
        $member = User::findOrFail($id);
        $this->assertTrue(Hash::check($password, $member->password));
        $this->assertNotNull($member->credential);
        $this->assertDatabaseHas('user_operations', ['user_id' => $id, 'actor_id' => $admin->id, 'action' => 'created']);

        $this->mcpTool($bearer, 'members_list', ['q' => 'member_one'])->assertOk()
            ->assertJsonPath('result.structuredContent.members.0.id', $id)
            ->assertJsonMissingPath('result.structuredContent.members.0.password');
        $this->mcpTool($bearer, 'member_get', ['member_id' => $admin->id])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'forbidden');
        $this->mcpTool($bearer, 'member_status_set', ['member_id' => $id, 'is_active' => false, 'idempotency_key' => 'disable-member'])
            ->assertOk()->assertJsonPath('result.structuredContent.is_active', false);
        $new = ['member_id' => $id, 'password' => 'new-temp-password', 'password_confirmation' => 'new-temp-password', 'idempotency_key' => 'reset-password'];
        $this->mcpTool($bearer, 'member_password_reset', $new)->assertOk()
            ->assertJsonPath('result.structuredContent.must_change_password', true)->assertDontSee($new['password']);
        $this->assertTrue(Hash::check($new['password'], $member->refresh()->password));
        $this->assertSame(3, $member->auth_version);
        $this->mcpTool($bearer, 'member_password_reset', $new)->assertOk()->assertJsonPath('result.isError', false);
        $this->assertSame(3, $member->refresh()->auth_version);
        $this->assertStringNotContainsString($password, DB::table('admin_mcp_calls')->get()->toJson());
    }

    public function test_sensitive_export_requires_https_and_same_scope_and_token_for_both_pickup_paths(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        app(\App\Services\MemberCredentialService::class)->create($admin, $member);
        $secret = $member->credential->subscription_token;
        [$read] = $this->issueMcpToken($admin);
        [$bearer, $token] = $this->issueMcpToken($admin, [AdminMcpToken::SENSITIVE]);
        [$otherToken] = $this->issueMcpToken($admin, [AdminMcpToken::SENSITIVE]);
        $memberInput = ['member_id' => $member->id];

        $this->mcpTool($read, 'member_credential_get', $memberInput)->assertOk()->assertDontSee($secret)
            ->assertJsonPath('result.structuredContent.subscription_version', 1);
        $this->mcpTool($read, 'member_credential_token_export', $memberInput, secure: true)->assertBadRequest();
        $this->mcpTool($bearer, 'member_credential_token_export', $memberInput)->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'forbidden');
        $issued = $this->mcpTool($bearer, 'member_credential_token_export', $memberInput, secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.attachment.filename', 'subscription-token.txt')->assertDontSee($secret);
        $uri = $issued->json('result.structuredContent.attachment.uri');
        $encrypted = Cache::get('admin-mcp:attachment:'.Str::afterLast($uri, '/'));
        $this->assertIsString($encrypted);
        $this->assertStringNotContainsString($secret, $encrypted);
        $this->mcp('resources/read', $bearer, ['uri' => $uri], secure: true)->assertOk()
            ->assertJsonPath('result.contents.0.text', $secret);
        $this->mcpTool($bearer, 'attachment_get', ['uri' => $uri], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.contents', $secret);
        $this->mcpTool($otherToken, 'attachment_get', ['uri' => $uri], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'not_found')->assertDontSee($secret);
        $this->mcp('resources/read', $otherToken, ['uri' => $uri], secure: true)->assertDontSee($secret);
        $this->travel(6)->minutes();
        $this->mcpTool($bearer, 'attachment_get', ['uri' => $uri], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'not_found')->assertDontSee($secret);
        $this->delete(route('settings.mcp.destroy', $token->id))->assertRedirect();
        $this->mcp('resources/read', $bearer, ['uri' => $uri], secure: true)->assertUnauthorized();
        $this->assertStringNotContainsString($secret, DB::table('admin_mcp_calls')->get()->toJson());
    }

    public function test_credential_pickup_and_web_token_view_share_the_rate_limit(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        app(\App\Services\MemberCredentialService::class)->create($admin, $member);
        [$bearer] = $this->issueMcpToken($admin, [AdminMcpToken::SENSITIVE]);

        for ($i = 0; $i < 9; $i++) {
            $this->post('https://localhost/members/'.$member->id.'/credentials/tokens')->assertOk();
        }
        $this->mcpTool($bearer, 'member_credential_token_export', ['member_id' => $member->id], secure: true)
            ->assertOk()->assertJsonPath('result.isError', false);
        $this->post('https://localhost/members/'.$member->id.'/credentials/tokens')->assertTooManyRequests();
        $this->mcpTool($bearer, 'member_credential_token_export', ['member_id' => $member->id], secure: true)
            ->assertOk()->assertJsonPath('result.structuredContent.code', 'rate_limited');
    }

    public function test_credential_rotation_replays_the_first_result_and_rejects_stale_versions(): void
    {
        $member = User::factory()->create();
        [$bearer] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $input = ['member_id' => $member->id, 'idempotency_key' => 'legacy-credential'];
        $this->mcpTool($bearer, 'member_credential_create', $input)->assertOk()
            ->assertJsonPath('result.structuredContent.subscription_version', 1);
        $old = $member->credential;
        $params = [...$input, 'idempotency_key' => 'rotate', 'confirm_rotation' => true, 'connection_version' => 1, 'subscription_version' => 1];
        $rotation = $this->mcpTool($bearer, 'member_credential_rotate', $params)->assertOk()
            ->assertJsonPath('result.structuredContent.subscription_version', 2)->assertDontSee($old->subscription_token);
        $replay = $this->mcpTool($bearer, 'member_credential_rotate', $params)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $rotation->json('result.structuredContent.call_id'));
        $this->assertSame($rotation->json('result.structuredContent'), $replay->json('result.structuredContent'));
        $this->mcpTool($bearer, 'member_credential_rotate', [...$params, 'idempotency_key' => 'stale'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');
        $this->assertSame(2, $old->fresh()->subscription_version);
        $this->assertNotSame($old->subscription_token, $old->fresh()->subscription_token);
        $this->assertNotSame($old->connection_uuid, $old->fresh()->connection_uuid);
        $this->assertDatabaseCount('member_credential_operations', 2);
    }

    public function test_password_change_link_is_bound_to_the_admin_consumed_in_web_and_readable_after_reissue(): void
    {
        $admin = User::factory()->admin()->create();
        [$bearer] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $requested = $this->mcpTool($bearer, 'account_password_change_request', ['idempotency_key' => 'web-password'])->assertOk()
            ->assertJsonPath('result.structuredContent.status', 'awaiting_web');
        $id = $requested->json('result.structuredContent.call_id');
        $url = $requested->json('result.structuredContent.url');
        $this->signIn(User::factory()->admin()->create())->get($url)->assertNotFound();
        $this->signIn($admin)->get($url)->assertOk()->assertSee('name="mcp_call"', false);
        $this->put(route('password.update'), [
            'mcp_call' => $id, 'current_password' => 'incorrect-password', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password',
        ])->assertSessionHasErrors('current_password');
        $this->put(route('password.update'), [
            'mcp_call' => $id, 'current_password' => 'test-password-123', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password',
        ])->assertRedirect(route('home'));
        $this->mcp('tools/list', $bearer)->assertUnauthorized();
        $this->get($url)->assertNotFound();
        [$fresh] = $this->issueMcpToken($admin->fresh());
        $this->mcpTool($fresh, 'mcp_call_get', ['call_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.call.result.status', 'completed')
            ->assertDontSee('replacement-password');
    }
}
