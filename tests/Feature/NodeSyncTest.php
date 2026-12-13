<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\Node;
use App\Models\Plan;
use App\Models\User;
use App\Models\Vps;
use App\Services\MemberCredentialService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class NodeSyncTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    private User $admin;
    private Node $node;
    private AccessGroup $group;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-17T12:00:00Z'));
        $this->admin = User::factory()->admin()->create();
        $this->group = AccessGroup::create(['name' => '授权组', 'is_active' => true]);
        $this->plan = Plan::create(['name' => '分配来源', 'quota_gib' => 1, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $this->plan->accessGroups()->attach($this->group);
        $fixture = $this->fixture('config');
        $this->node = $this->node(['port' => 31443, 'reality_private_key' => $fixture['tls_settings']['private_key'], 'reality_short_id' => $fixture['tls_settings']['short_id'][0]]);
        $this->node->accessGroups()->attach($this->group);
    }

    public function test_configuration_matches_the_fixed_backend_contract_and_exports_only_this_nodes_connection_secrets(): void
    {
        $other = $this->node();
        $member = $this->member();
        $response = $this->api('config')->assertOk()->assertExactJson($this->fixture('config'))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('Set-Cookie'));
        foreach ([$this->node->api_key, $this->node->api_key_hash, $other->reality_private_key, $member->credential->subscription_token,
            $this->node->getRawOriginal('reality_private_key'), $member->credential->connection_uuid] as $secret) {
            $response->assertDontSee($secret, false);
        }
    }

    public function test_configuration_etags_follow_payload_changes_and_support_conditional_requests(): void
    {
        $etag = $this->api('config')->assertOk()->headers->get('ETag');
        $this->assertMatchesRegularExpression('/\A"[0-9a-f]{64}"\z/', $etag);
        $this->api('config', ['If-None-Match' => $etag])->assertStatus(304)->assertContent('')->assertHeader('ETag', $etag);
        $this->api('config', ['If-None-Match' => '"other", W/'.$etag])->assertStatus(304);
        $this->node->update(['name' => '仅改显示名', 'sort_order' => 99]);
        $this->api('config', ['If-None-Match' => $etag])->assertStatus(304);
        $this->node->update(['port' => 31444, 'server_name' => 'example.com', 'handshake_address' => '127.0.0.1', 'handshake_port' => 8443]);
        $changed = $this->api('config', ['If-None-Match' => $etag])->assertOk()->assertJsonPath('server_port', 31444)
            ->assertJsonPath('tls_settings.server_name', 'example.com')->assertJsonPath('tls_settings.dest', '127.0.0.1:8443');
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
    }

    public function test_users_match_the_contract_are_sorted_and_do_not_expose_subscription_or_node_secrets(): void
    {
        $first = $this->member();
        $second = $this->member(['quota_gib' => null]);
        foreach ($this->fixture('users')['users'] as $row) {
            User::findOrFail($row['id'])->credential->forceFill(['connection_uuid' => $row['uuid']])->save();
        }
        $response = $this->api('users')->assertOk()->assertExactJson($this->fixture('users'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('Set-Cookie'));
        foreach ([$first->fresh()->credential, $second->fresh()->credential] as $credential) {
            foreach ([$credential->subscription_token, $credential->subscription_token_hash, $credential->getRawOriginal('connection_uuid')] as $secret) {
                $response->assertDontSee($secret, false);
            }
        }
        $response->assertDontSee($this->node->api_key, false)->assertDontSee($this->node->reality_private_key, false);
    }

    #[DataProvider('entitlements')]
    public function test_only_current_personal_entitlements_with_remaining_quota_are_authorized(array $assignment, bool $allowed): void
    {
        $member = $this->member($assignment);
        $before = $member->assignment->getRawOriginal();
        $response = $this->api('users')->assertOk();
        $this->assertSame($allowed ? [$member->id] : [], array_column($response->json('users'), 'id'));
        $this->assertSame($before, $member->fresh()->assignment->getRawOriginal());
    }

    public static function entitlements(): array
    {
        $gib = MemberAssignment::BYTES_PER_GIB;
        $max = 2147483647 * $gib;

        return [
            'available' => [[], true], 'unlimited' => [['quota_gib' => null], true],
            'zero' => [['quota_gib' => 0, 'upload_bytes' => 0, 'download_bytes' => 0], false],
            'exact quota' => [['quota_gib' => 1, 'upload_bytes' => 500, 'download_bytes' => $gib - 500], false],
            'over quota' => [['quota_gib' => 1, 'upload_bytes' => 501, 'download_bytes' => $gib - 500], false],
            'one byte left' => [['quota_gib' => 1, 'upload_bytes' => 499, 'download_bytes' => $gib - 500], true],
            'revoked' => [['revoked_at' => '2026-10-17 11:59:00'], false],
            'expired' => [['expires_at' => '2026-10-17 11:59:00'], false],
            'expires now' => [['expires_at' => '2026-10-17 12:00:00'], false],
            'expires next second' => [['expires_at' => '2026-10-17 12:00:01'], true],
            'unlimited expired' => [['quota_gib' => null, 'expires_at' => '2026-10-17 12:00:00'], false],
            'maximum one byte left' => [['quota_gib' => 2147483647, 'upload_bytes' => $max - 9, 'download_bytes' => 8], true],
            'maximum exact' => [['quota_gib' => 2147483647, 'upload_bytes' => $max - 8, 'download_bytes' => 8], false],
            'large combined counters' => [['upload_bytes' => PHP_INT_MAX, 'download_bytes' => PHP_INT_MAX], false],
            'unlimited large counters' => [['quota_gib' => null, 'upload_bytes' => PHP_INT_MAX, 'download_bytes' => PHP_INT_MAX], true],
            'reset due is not a reset' => [['quota_gib' => 1, 'upload_bytes' => $gib, 'download_bytes' => 0, 'next_reset_at' => '2026-10-17 11:00:00'], false],
        ];
    }

    public function test_inactive_admin_unassigned_and_legacy_members_without_credentials_are_not_authorized(): void
    {
        $this->member([], ['is_active' => false]);
        $this->member([], [], false);
        $adminMember = $this->member();
        $adminMember->forceFill(['is_admin' => true])->save();
        $unassigned = User::factory()->create();
        app(MemberCredentialService::class)->create($this->admin, $unassigned);
        $this->api('users')->assertOk()->assertExactJson(['users' => []]);
        $this->assertDatabaseCount('member_credentials', 3);
        $this->assertDatabaseCount('member_credential_operations', 3);
    }

    public function test_access_groups_follow_bound_plans_are_active_node_scoped_and_never_duplicate_a_member(): void
    {
        $first = $this->member();
        $otherGroup = AccessGroup::create(['name' => '另一个组', 'is_active' => true]);
        $otherNode = $this->node();
        $otherNode->accessGroups()->attach($otherGroup);
        $otherPlan = Plan::create(['name' => '另一套餐', 'quota_gib' => 1, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $otherPlan->accessGroups()->attach($otherGroup);
        $second = $this->member(['plan_id' => $otherPlan->id]);
        $this->api('users')->assertOk()->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $first->id);
        $this->api('users', [], $otherNode)->assertOk()->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $second->id);
        $this->plan->accessGroups()->attach($otherGroup);
        $this->node->accessGroups()->attach($otherGroup);
        $this->api('users')->assertOk()->assertJsonCount(2, 'users');
        $this->group->update(['is_active' => false]);
        $otherGroup->update(['is_active' => false]);
        $this->api('users')->assertOk()->assertExactJson(['users' => []]);
        $this->group->update(['is_active' => true]);
        $this->api('users')->assertOk()->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $first->id);
        $this->plan->accessGroups()->sync([]);
        $this->api('users')->assertOk()->assertExactJson(['users' => []]);
        $this->plan->accessGroups()->sync([$this->group->id]);
        $this->node->accessGroups()->sync([]);
        $this->api('users')->assertOk()->assertExactJson(['users' => []]);
    }

    public function test_plan_changes_apply_live_while_disabling_plan_and_password_resets_keep_authorization(): void
    {
        $member = $this->member([], ['must_change_password' => true]);
        $etag = $this->api('users')->assertOk()->assertJsonCount(1, 'users')->headers->get('ETag');
        $this->plan->update(['is_active' => false]);
        $member->forceFill(['auth_version' => $member->auth_version + 1])->save();
        $this->api('users', ['If-None-Match' => $etag])->assertStatus(304);
        $this->plan->update(['quota_gib' => 0]);
        $this->api('users', ['If-None-Match' => $etag])->assertOk()->assertExactJson(['users' => []]);
        $this->plan->update(['quota_gib' => 2]);
        $this->api('users')->assertOk()->assertJsonCount(1, 'users');
        $this->plan->accessGroups()->sync([]);
        $this->api('users')->assertOk()->assertExactJson(['users' => []]);
    }

    public function test_empty_snapshots_expiry_and_recovery_replace_cached_authorizations_without_false_304s(): void
    {
        $member = $this->member(['expires_at' => now()->addMinute()]);
        $initial = $this->api('users')->assertOk()->headers->get('ETag');
        $this->api('users', ['If-None-Match' => $initial])->assertStatus(304)->assertContent('');
        $this->travel(1)->minutes();
        $empty = $this->api('users', ['If-None-Match' => $initial])->assertOk()->assertExactJson(['users' => []])->headers->get('ETag');
        $this->assertNotSame($initial, $empty);
        $this->api('users', ['If-None-Match' => $empty])->assertStatus(304);
        $member->assignment->update(['expires_at' => null]);
        $this->api('users', ['If-None-Match' => $empty])->assertOk()->assertJsonPath('users.0.id', $member->id);
        $member->forceFill(['is_active' => false])->save();
        $this->api('users', ['If-None-Match' => $initial])->assertOk()->assertExactJson(['users' => []]);
    }

    public function test_credential_reset_updates_the_node_user_snapshot(): void
    {
        $member = $this->member();
        $other = $this->member();
        $oldUuid = $member->credential->connection_uuid;
        $etag = $this->api('users')->assertOk()->headers->get('ETag');
        app(MemberCredentialService::class)->rotate($this->admin, $member, 1, 1);
        $this->api('users', ['If-None-Match' => $etag])->assertOk()->assertDontSee($oldUuid, false)
            ->assertJsonPath('users.0.uuid', $member->fresh()->credential->connection_uuid)
            ->assertJsonPath('users.1.uuid', $other->credential->connection_uuid);
    }

    #[DataProvider('resources')]
    public function test_conditional_requests_still_require_valid_node_authentication_and_a_supported_enabled_profile(string $resource): void
    {
        $etag = $this->api($resource)->assertOk()->headers->get('ETag');
        $headers = ['If-None-Match' => $etag];
        $this->signIn($this->admin)->get('https://localhost/api/node/v1/'.$resource, $headers)->assertUnauthorized();
        $other = $this->node();
        $this->api($resource, [...$headers, 'X-Nanmonee-Node-Id' => (string) $other->id])->assertUnauthorized();
        $this->node->update(['is_active' => false]);
        $this->api($resource, $headers)->assertForbidden();
        $this->node->update(['is_active' => true]);
        $this->assertCheckViolation($this->assertDatabaseRestricts(
            fn () => DB::table('nodes')->where('id', $this->node->id)->update(['protocol' => 'unknown']),
            'The schema must reject an unknown protocol.',
        ));
        $this->assertSame($etag, $this->api($resource)->assertOk()->headers->get('ETag'));
        $this->put(route('nodes.api-key.update', $this->node), ['version' => 1, 'confirm_rotation' => 1])->assertRedirect();
        $this->api($resource, $headers)->assertUnauthorized();
        $this->api($resource, [], $this->node->fresh())->assertOk();
    }

    #[DataProvider('resources')]
    public function test_decryption_failures_return_a_safe_error_instead_of_a_cached_or_empty_success(string $resource): void
    {
        $member = $this->member();
        $etag = $this->api($resource)->assertOk()->headers->get('ETag');
        config(['app.debug' => true]);
        Log::spy();
        if ($resource === 'config') {
            DB::table('nodes')->where('id', $this->node->id)->update(['reality_private_key' => 'broken ciphertext']);
        } else {
            DB::table('member_credentials')->where('user_id', $member->id)->update(['connection_uuid' => 'broken ciphertext']);
        }
        $this->api($resource, ['If-None-Match' => $etag])->assertStatus(500)->assertExactJson(['message' => 'Internal Server Error']);
        Log::shouldHaveReceived('error')->once()->with('Node API request failed', ['exception_type' => \Illuminate\Contracts\Encryption\DecryptException::class]);
    }

    public function test_polling_is_readonly_for_accounts_allocations_credentials_and_audits(): void
    {
        $this->member();
        $tables = ['users', 'member_assignments', 'member_credentials', 'member_credential_operations', 'node_operations'];
        $nodeBefore = $this->node->fresh()->getRawOriginal();
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (['config', 'users'] as $resource) {
            $etag = $this->api($resource)->assertOk()->headers->get('ETag');
            $this->api($resource, ['If-None-Match' => $etag])->assertStatus(304);
        }
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->toJson(), $table);
        }
        $nodeAfter = $this->node->fresh()->getRawOriginal();
        unset($nodeBefore['last_seen_at'], $nodeAfter['last_seen_at']);
        $this->assertSame($nodeBefore, $nodeAfter);
        $this->assertNotNull($this->node->fresh()->last_seen_at);
    }

    public function test_delivery_provenance_is_node_scoped_idempotent_and_kept_after_authorization_removal(): void
    {
        $member = $this->member();
        $other = $this->node();
        $this->api('users', [], $other)->assertOk()->assertExactJson(['users' => []]);
        $this->assertDatabaseCount('node_traffic_grants', 0);
        $etag = $this->api('users')->assertOk()->headers->get('ETag');
        $before = DB::table('node_traffic_grants')->sole();
        $this->assertSame($this->node->id, $before->node_id);
        $this->assertSame($member->id, $before->user_id);
        $this->travel(1)->minutes();
        $this->api('users', ['If-None-Match' => $etag])->assertStatus(304);
        $this->assertEquals($before, DB::table('node_traffic_grants')->sole());
        $this->plan->accessGroups()->sync([]);
        $this->api('users')->assertOk()->assertExactJson(['users' => []]);
        $this->assertEquals($before, DB::table('node_traffic_grants')->sole());
    }

    public static function resources(): array
    {
        return [['config'], ['users']];
    }

    public function test_weekly_access_requires_both_quotas_and_recovers_at_the_later_boundary(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T15:00:00Z'));
        $this->plan->update(['reset_mode' => ResetMode::WeeklyMonday, 'quota_gib' => 3, 'five_hour_quota_gib' => 1]);
        $member = $this->member(['upload_bytes' => 0, 'download_bytes' => 3 * MemberAssignment::BYTES_PER_GIB,
            'next_reset_at' => now()->addHour(), 'five_hour_started_at' => now(), 'five_hour_used_bytes' => MemberAssignment::BYTES_PER_GIB]);
        $this->api('users')->assertOk()->assertJsonCount(0, 'users');
        $this->travel(1)->hours();
        $this->api('users')->assertOk()->assertJsonCount(0, 'users');
        $this->artisan('usage:reset-due')->assertSuccessful();
        $this->assertSame(0, $member->fresh()->assignment->download_bytes);
        $this->travel(14399)->seconds();
        $this->api('users')->assertOk()->assertJsonCount(0, 'users');
        $this->travel(1)->seconds();
        $this->api('users')->assertOk()->assertJsonPath('users.0.id', $member->id);
        $member->assignment->forceFill(['upload_bytes' => 3 * MemberAssignment::BYTES_PER_GIB])->save();
        $this->api('users')->assertOk()->assertJsonCount(0, 'users');
        $this->travelTo(CarbonImmutable::parse('2026-12-20T16:00:00Z'));
        $this->api('users')->assertOk()->assertJsonPath('users.0.id', $member->id);
    }

    private function api(string $resource, array $headers = [], ?Node $node = null)
    {
        $node ??= $this->node;

        return $this->get('https://localhost/api/node/v1/'.$resource, [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
            ...$headers,
        ]);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/xboard-node-v1.13/'.$name.'-response.json')), true);
    }

    private function node(array $attributes = []): Node
    {
        $private = $attributes['reality_private_key'] ?? sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $public = sodium_bin2base64(sodium_crypto_scalarmult_base(sodium_base642bin($private, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $token = bin2hex(random_bytes(32));

        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps(['public_address' => 'node.example.com']);

        return $this->makeNode([
            'name' => '同步节点', 'server_name' => 'www.microsoft.com',
            'handshake_address' => 'www.microsoft.com', 'handshake_port' => 443, 'sort_order' => 0, 'is_active' => true,
            'reality_private_key' => $private, 'reality_public_key' => $public, 'reality_short_id' => bin2hex(random_bytes(8)),
            'api_key' => $token, 'api_key_hash' => hash('sha256', $token), 'api_key_version' => 1, 'api_key_rotated_at' => now(), ...$attributes,
        ], $vps);
    }

    private function member(array $attributes = [], array $user = [], bool $credential = true): User
    {
        $member = User::factory()->create($user);
        $planId = $attributes['plan_id'] ?? $this->plan->id;
        if (array_key_exists('quota_gib', $attributes)) {
            $plan = Plan::create(['name' => '专项套餐', 'quota_gib' => $attributes['quota_gib'], 'reset_mode' => ResetMode::Never, 'is_active' => true]);
            $plan->accessGroups()->attach($this->group);
            $planId = $plan->id;
            unset($attributes['quota_gib']);
        }
        unset($attributes['plan_id']);
        MemberAssignment::forceCreate([
            'user_id' => $member->id, 'plan_id' => $planId,
            'upload_bytes' => 200, 'download_bytes' => 300,
            'assigned_at' => now(), 'expires_at' => null, ...$attributes,
        ]);
        if ($credential) {
            app(MemberCredentialService::class)->create($this->admin, $member);
        }

        return $member->fresh();
    }
}
