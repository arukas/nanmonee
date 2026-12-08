<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AdminMcpToken;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_routes_are_disabled_by_default_and_web_signing_requires_an_admin_session(): void
    {
        $this->get(route('settings.mcp.index'))->assertRedirect(route('login'));
        $this->mcp('tools/list')->assertUnauthorized()->assertHeader('WWW-Authenticate');

        $member = User::factory()->create();
        $this->signIn($member)->get(route('settings.mcp.index'))->assertForbidden();
        $this->post(route('settings.mcp.store'), ['name' => '成员客户端', 'days' => 1])->assertForbidden();

        config(['admin-mcp.enabled' => false]);
        $this->signIn(User::factory()->admin()->create())->get(route('settings.mcp.index'))->assertNotFound();
        $this->mcp('tools/list')->assertNotFound();
        $this->assertDatabaseCount('admin_mcp_tokens', 0);
    }

    public function test_admin_can_issue_a_token_for_365_days(): void
    {
        $this->freezeSecond();
        $this->signIn(User::factory()->admin()->create())
            ->get(route('settings.mcp.index'))->assertOk()->assertSee('365 天');
        $this->post(route('settings.mcp.store'), ['name' => '年度客户端', 'days' => '365'])->assertOk();

        $this->assertTrue(AdminMcpToken::sole()->expires_at->equalTo(now()->addDays(365)));
    }

    public function test_renewal_window_preserves_remaining_time_and_repeated_submissions_do_not_extend_twice(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->admin()->create();
        [$plain, $token] = $this->issueMcpToken($owner);
        $token->forceFill(['expires_at' => now()->addDays(3)])->save();
        $url = route('settings.mcp.renew', $token->id);
        $data = ['renew_days' => '1', 'expected_expiry' => $token->expires_at->timestamp];
        $this->get(route('settings.mcp.index'))->assertDontSee($url);
        $this->patch($url, $data)->assertSessionHasErrors('renew_days');
        $this->travel(1)->seconds();
        $this->get(route('settings.mcp.index'))->assertSee($url);
        $this->signIn(User::factory()->admin()->create())->patch($url, $data)->assertNotFound();
        $this->signIn($owner)->patch($url, $data)->assertRedirect(route('settings.mcp.index'));
        $this->assertTrue($token->fresh()->expires_at->equalTo($token->expires_at->addDay()));
        $this->mcp('tools/list', $plain)->assertOk();

        $this->travel(2)->days();
        $this->patch($url, $data)->assertSessionHasErrors('renew_days');
        $this->assertSame(1, DB::table('admin_mcp_calls')->where('tool', 'token_renew')->count());
    }

    public function test_expired_token_renews_from_now_but_revoked_and_invalidated_tokens_cannot_renew(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->admin()->create();
        [$plain, $token] = $this->issueMcpToken($owner);
        $token->forceFill(['expires_at' => now()->subMonth()])->save();
        $url = route('settings.mcp.renew', $token->id);
        $data = ['renew_days' => 365, 'expected_expiry' => $token->expires_at->timestamp];
        $this->mcp('tools/list', $plain)->assertUnauthorized();
        $this->patch($url, [...$data, 'renew_days' => 366])->assertSessionHasErrors('renew_days');
        $this->patch($url, $data)->assertRedirect(route('settings.mcp.index'));
        $this->assertTrue($token->fresh()->expires_at->equalTo(now()->addDays(365)));
        $this->mcp('tools/list', $plain)->assertOk();

        $token->forceFill(['expires_at' => now(), 'revoked_at' => now()])->save();
        $data['expected_expiry'] = $token->expires_at->timestamp;
        $this->patch($url, $data)->assertSessionHasErrors('renew_days');
        $this->get(route('settings.mcp.index'))->assertDontSee($url);
        $token->forceFill(['revoked_at' => null, 'auth_version' => $owner->auth_version - 1])->save();
        $this->patch($url, $data)->assertSessionHasErrors('renew_days');
        $this->assertSame(1, DB::table('admin_mcp_calls')->where('tool', 'token_renew')->count());
    }

    public function test_issuance_reveals_token_once_and_ownership_controls_listing_and_revocation(): void
    {
        $owner = User::factory()->admin()->create();
        $this->signIn($owner)->postJson(route('settings.mcp.store'), [
            'name' => '缺少管理权限',
            'days' => 1,
            'scopes' => [AdminMcpToken::OPERATIONS],
        ])->assertUnprocessable()->assertJsonValidationErrors('scopes');
        $this->assertDatabaseCount('admin_mcp_tokens', 0);

        [$plain, $token] = $this->issueMcpToken($owner);
        $this->assertMatchesRegularExpression(AdminMcpToken::PATTERN, $plain);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertSame([AdminMcpToken::QUERY], $token->scopes);
        $this->get(route('settings.mcp.index'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($token->prefix)->assertDontSee($plain)->assertDontSee($token->token_hash);
        $this->assertDatabaseHas('admin_mcp_calls', ['admin_mcp_token_id' => $token->id, 'actor_id' => $owner->id, 'tool' => 'token_issue']);

        $other = User::factory()->admin()->create();
        $this->signIn($other)->get(route('settings.mcp.index'))->assertOk()->assertDontSee($token->name);
        $this->delete(route('settings.mcp.destroy', $token->id))->assertNotFound();
        $this->mcp('tools/list', $plain)->assertOk();

        $this->signIn($owner)->delete(route('settings.mcp.destroy', $token->id))->assertRedirect(route('settings.mcp.index'));
        $this->mcp('tools/list', $plain)->assertUnauthorized();
        $this->delete(route('settings.mcp.destroy', $token->id))->assertRedirect(route('settings.mcp.index'));
        $this->assertSame(1, DB::table('admin_mcp_calls')->where('tool', 'token_revoke')->count());
        $this->assertNotNull($token->refresh()->revoked_at);
        $this->assertStringNotContainsString($plain, DB::table('admin_mcp_calls')->get()->toJson());
    }

    public function test_stateless_handshake_discovery_and_account_use_the_bearer_owner(): void
    {
        $owner = User::factory()->admin()->create();
        [$plain, $token] = $this->issueMcpToken($owner);
        $other = User::factory()->admin()->create();
        $this->signIn($other);
        $this->mcp('tools/list')->assertUnauthorized();

        $this->mcp('initialize', $plain, [
            'protocolVersion' => '2025-11-25',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'feature-test', 'version' => '1'],
        ])->assertOk()->assertJsonPath('result.protocolVersion', '2025-11-25')
            ->assertHeaderMissing('Set-Cookie')->assertHeader('Cache-Control', 'no-store, private');

        $this->mcp('tools/list', $plain)->assertOk()
            ->assertJsonPath('result.tools.0.name', 'account_get')
            ->assertJsonPath('result.tools.1.name', 'member_usage_get')
            ->assertJsonPath('result.tools.1.annotations.readOnlyHint', true);
        $this->mcpTool($plain, 'account_get')->assertOk()
            ->assertJsonPath('result.structuredContent.id', $owner->id)
            ->assertJsonPath('result.structuredContent.username', $owner->username)
            ->assertJsonMissingPath('result.structuredContent.password');
        $this->assertAuthenticatedAs($other);
        $this->assertNotNull($token->fresh()->last_used_at);
        $this->mcpTool($plain, 'fake_tool')->assertBadRequest()->assertJsonPath('error.code', -32602);
    }

    public function test_bearer_authorization_checks_origin_expiry_version_status_and_role_on_each_request(): void
    {
        $admin = User::factory()->admin()->create();
        [$plain, $token] = $this->issueMcpToken($admin);

        $this->mcp('tools/list', $plain, headers: ['Origin' => 'https://untrusted.example'])->assertForbidden();
        $this->mcp('tools/list', $plain, headers: ['Origin' => 'http://localhost:8080'])->assertForbidden();
        $this->mcp('tools/list', $plain, headers: ['Origin' => config('app.url')])->assertOk();
        $this->mcp('tools/list', str_repeat('f', 64))->assertUnauthorized();
        $admin->forceFill(['is_active' => false])->save();
        $this->mcp('tools/list', $plain)->assertUnauthorized();
        $admin->increment('auth_version', 1, ['is_active' => true]);
        $this->mcp('tools/list', $plain)->assertUnauthorized();

        [$fresh, $activeToken] = $this->issueMcpToken($admin->fresh());
        $admin->forceFill(['is_admin' => false])->save();
        $this->mcp('tools/list', $fresh)->assertUnauthorized();
        $admin->forceFill(['is_admin' => true])->save();
        $activeToken->forceFill(['expires_at' => now()])->save();
        $this->mcp('tools/list', $fresh)->assertUnauthorized();
        $this->assertNull($activeToken->fresh()->last_used_at);
    }

    public function test_source_and_token_rates_are_independent(): void
    {
        [$plain] = $this->issueMcpToken(User::factory()->admin()->create());

        foreach (range(1, 60) as $attempt) {
            $this->mcp('tools/list', $plain)->assertOk();
        }
        $this->mcp('tools/list', $plain)->assertTooManyRequests()->assertHeader('Retry-After');

        foreach (range(1, 59) as $attempt) {
            $this->mcp('tools/list')->assertUnauthorized();
        }
        $this->mcp('tools/list')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_current_usage_reuses_web_policy_and_status_and_preserves_large_counters(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $plan = Plan::forceCreate([
            'name' => '精确用量',
            'quota_gib' => 1,
            'reset_mode' => ResetMode::Never,
            'is_active' => true,
        ]);
        MemberAssignment::forceCreate([
            'user_id' => $member->id,
            'plan_id' => $plan->id,
            'assigned_at' => now(),
            'upload_bytes' => PHP_INT_MAX,
            'download_bytes' => PHP_INT_MAX,
        ]);
        [$plain, $token] = $this->issueMcpToken($admin);

        $web = $this->get(route('members.usage', $member))->assertOk()->assertViewHas('remainingBytes', 0);
        $response = $this->mcpTool($plain, 'member_usage_get', ['member_id' => $member->id])->assertOk()
            ->assertJsonPath('result.structuredContent.used_bytes', '18446744073709551614')
            ->assertJsonPath('result.structuredContent.remaining_bytes', '0')
            ->assertJsonPath('result.structuredContent.status', $web->viewData('status'))
            ->assertJsonPath('result.structuredContent.business_timezone', $web->viewData('settings')->business_timezone);
        $this->assertDatabaseHas('admin_mcp_calls', [
            'id' => $response->json('result.structuredContent.call_id'),
            'actor_id' => $admin->id,
            'admin_mcp_token_id' => $token->id,
            'tool' => 'member_usage_get',
            'target_id' => (string) $member->id,
            'result_code' => 'ok',
        ]);
        $this->get(route('members.usage', $admin))->assertForbidden();
        $this->mcpTool($plain, 'member_usage_get', ['member_id' => $admin->id])->assertOk()
            ->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.code', 'forbidden');
        $this->mcpTool($plain, 'member_usage_get', ['member_id' => $plain])->assertOk()->assertDontSee($plain)
            ->assertJsonPath('result.structuredContent.code', 'validation_failed');
        $this->assertStringNotContainsString($plain, DB::table('admin_mcp_calls')->get()->toJson());
    }
}
