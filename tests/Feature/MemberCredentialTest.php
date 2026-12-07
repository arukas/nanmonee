<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\MemberCredential;
use App\Models\MemberCredentialOperation;
use App\Models\Plan;
use App\Models\User;
use App\Services\MemberCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class MemberCredentialTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    public function test_new_members_receive_independent_encrypted_credentials_and_a_redacted_audit(): void
    {
        $actor = User::factory()->admin()->create();
        $this->signIn($actor);
        foreach (['first_member', 'second_member'] as $username) {
            $this->post('/members', [
                'name' => $username, 'username' => $username,
                'password' => 'temporary-password-123', 'password_confirmation' => 'temporary-password-123',
                'connection_uuid' => 'injected', 'subscription_token' => 'injected',
                'subscription_token_hash' => 'injected', 'connection_version' => 99,
            ])->assertRedirect();
        }
        $credentials = MemberCredential::orderBy('id')->get();
        $this->assertCount(2, $credentials);
        $this->assertNotSame($credentials[0]->connection_uuid, $credentials[1]->connection_uuid);
        $this->assertNotSame($credentials[0]->subscription_token, $credentials[1]->subscription_token);
        foreach ($credentials as $credential) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $credential->connection_uuid);
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $credential->subscription_token);
            $this->assertSame(hash('sha256', $credential->subscription_token), $credential->subscription_token_hash);
            $this->assertSame(1, $credential->connection_version);
            $this->assertSame(1, $credential->subscription_version);
            foreach (['connection_uuid', 'subscription_token'] as $field) {
                $this->assertNotSame($credential->$field, $credential->getRawOriginal($field));
                $this->assertSame($credential->$field, Crypt::decryptString($credential->getRawOriginal($field)));
            }
            $this->assertSecretsAbsent($credential, $credential->toJson());
            $this->assertSecretsAbsent($credential, $credential->user->load('credential')->toJson());
            $operation = MemberCredentialOperation::where('credential_id', $credential->id)->sole();
            $this->assertSame($actor->id, $operation->actor_id);
            $this->assertSame('created', $operation->action);
            $this->assertNull($operation->values_before);
            $this->assertSecretsAbsent($credential, $operation->toJson());
        }
        $this->assertDatabaseCount('member_assignments', 0);
        $this->assertNull($actor->fresh()->credential);
    }

    public function test_legacy_members_are_not_changed_on_get_and_initialization_is_idempotent(): void
    {
        $member = User::factory()->create();
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('members.credentials.show', $member))->assertOk()->assertSee('尚未生成访问凭证');
        $this->assertDatabaseCount('member_credentials', 0);
        $this->post(route('members.credentials.store', $member))->assertRedirect(route('members.credentials.show', $member));
        $before = MemberCredential::sole()->getAttributes();
        $this->travel(1)->hours();
        $this->post(route('members.credentials.store', $member))->assertRedirect();
        $this->assertSame($before, MemberCredential::sole()->getAttributes());
        $this->assertDatabaseCount('member_credential_operations', 1);
        $this->get(route('members.edit', $member))->assertOk()->assertSee(route('members.credentials.show', $member));
    }

    public function test_administrators_can_explicitly_reveal_only_the_members_subscription_token(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        app(MemberCredentialService::class)->create($admin, $member);
        $credential = $member->fresh()->credential;
        $url = 'https://localhost/members/'.$member->id.'/credentials';
        $this->signIn($member)->post($url.'/tokens')->assertForbidden();
        $this->signIn($admin)->get($url)->assertOk()->assertSee('查看订阅令牌')
            ->assertDontSee($credential->subscription_token);

        $response = $this->post($url.'/tokens')->assertOk()->assertSee($credential->subscription_token)->assertDontSee('迁入订阅令牌')
            ->assertDontSee($credential->connection_uuid)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_migration_promotes_only_existing_imported_tokens_and_drops_the_legacy_columns(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $service = app(MemberCredentialService::class);
        $service->create($admin, $member);
        $service->create($admin, $other);
        $before = $member->credential;
        $otherBefore = $other->credential->getAttributes();
        $token = str_repeat('a', 32);
        $ciphertext = Crypt::encryptString($token);

        (require database_path('migrations/2026_11_28_000001_add_legacy_subscription_to_member_credentials.php'))->up();
        DB::table('member_credentials')->where('id', $before->id)->update([
            'legacy_subscription_token' => $ciphertext,
            'legacy_subscription_token_hash' => hash('sha256', $token),
        ]);

        $this->travel(1)->minutes();
        (require database_path('migrations/2026_11_28_000003_promote_imported_subscription_tokens.php'))->up();

        $after = $before->fresh();
        $this->assertSame($token, $after->subscription_token);
        $this->assertSame($ciphertext, $after->getRawOriginal('subscription_token'));
        $this->assertSame(hash('sha256', $token), $after->subscription_token_hash);
        $this->assertFalse(MemberCredential::where('subscription_token_hash', $before->subscription_token_hash)->exists());
        $this->assertSame($before->subscription_version + 1, $after->subscription_version);
        $this->assertGreaterThan($before->subscription_rotated_at, $after->subscription_rotated_at);
        $this->assertSame($before->getRawOriginal('connection_uuid'), $after->getRawOriginal('connection_uuid'));
        $this->assertSame($otherBefore, $other->credential->fresh()->getAttributes());
        $this->assertFalse(Schema::hasColumn('member_credentials', 'legacy_subscription_token'));
        $this->assertFalse(Schema::hasColumn('member_credentials', 'legacy_subscription_token_hash'));
    }

    public function test_reset_replaces_both_secrets_and_records_one_public_operation(): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $service = app(MemberCredentialService::class);
        $service->create($actor, $member);
        $service->create($actor, $other);
        $otherBefore = $other->credential->getAttributes();
        $memberBefore = $member->fresh()->getAttributes();
        $plan = Plan::create(['name' => '保留额度', 'quota_gib' => 50, 'reset_mode' => ResetMode::Never]);
        $assignment = MemberAssignment::create([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'plan_name' => $plan->name,
            'quota_bytes' => 50 * MemberAssignment::BYTES_PER_GIB, 'reset_mode' => ResetMode::Never,
            'upload_bytes' => 111, 'download_bytes' => 222, 'assigned_at' => now(),
        ])->fresh();
        $assignmentBefore = $assignment->getAttributes();
        $original = $member->fresh()->credential;
        $original->forceFill(['connection_version' => 3])->save();
        $this->signIn($actor);
        $this->travel(1)->minutes();
        $this->put($this->rotateUrl($member), ['subscription_version' => 1, 'connection_version' => 3, 'confirm_rotation' => 1])->assertRedirect();
        $after = $original->fresh();
        $this->assertNotSame($original->subscription_token, $after->subscription_token);
        $this->assertNotSame($original->subscription_token_hash, $after->subscription_token_hash);
        $this->assertNotSame($original->connection_uuid, $after->connection_uuid);
        $this->assertNull(MemberCredential::where('subscription_token_hash', $original->subscription_token_hash)->first());
        $this->assertSame($after->id, MemberCredential::where('subscription_token_hash', hash('sha256', $after->subscription_token))->sole()->id);
        $this->assertSame(2, $after->subscription_version);
        $this->assertSame(4, $after->connection_version);
        $this->assertGreaterThan($original->subscription_rotated_at, $after->subscription_rotated_at);
        $this->assertEquals($after->subscription_rotated_at, $after->connection_rotated_at);
        $ops = MemberCredentialOperation::where('credential_id', $original->id)->orderBy('id')->get();
        $this->assertSame(['created', 'credentials_reset'], $ops->pluck('action')->all());
        $this->assertSame(3, $ops[1]->values_before['connection_version']);
        $this->assertSame(4, $ops[1]->values_after['connection_version']);
        $this->assertSame(2, $ops[1]->values_after['subscription_version']);
        $this->assertSecretsAbsent($original, $ops->toJson());
        $this->assertSecretsAbsent($after, $ops->toJson());
        $this->assertSame($otherBefore, $other->credential->fresh()->getAttributes());
        $this->assertSame($memberBefore, $member->fresh()->getAttributes());
        $this->assertSame($assignmentBefore, $assignment->fresh()->getAttributes());
        $page = $this->get(route('members.credentials.show', $member))->assertOk()->assertSee('关闭其既有 TCP/UDP 连接')->assertSee('通信故障会延迟生效');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertSecretsAbsent($after, $page->getContent());
        $this->assertSecretsAbsent($original, $page->getContent());
    }

    #[DataProvider('invalidRotations')]
    public function test_rotation_requires_explicit_confirmation_and_a_current_valid_version(array $data): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        app(MemberCredentialService::class)->create($actor, $member);
        $before = $member->credential->getAttributes();
        $this->signIn($actor)->from(route('members.credentials.show', $member));
        $this->put($this->rotateUrl($member), $data)->assertSessionHasErrors();
        $this->assertSame($before, $member->credential->fresh()->getAttributes());
        $this->assertDatabaseCount('member_credential_operations', 1);
    }

    public static function invalidRotations(): array
    {
        $versions = ['subscription_version' => 1, 'connection_version' => 1];
        $confirmed = ['confirm_rotation' => 1, ...$versions];

        return [
            'no confirmation' => [$versions], 'declined' => [[...$confirmed, 'confirm_rotation' => 0]],
            'no connection version' => [['subscription_version' => 1, 'confirm_rotation' => 1]],
            'no subscription version' => [['connection_version' => 1, 'confirm_rotation' => 1]],
            'zero' => [[...$confirmed, 'connection_version' => 0]], 'negative' => [[...$confirmed, 'connection_version' => -1]],
            'fraction' => [[...$confirmed, 'connection_version' => 1.5]], 'array' => [[...$confirmed, 'subscription_version' => [1]]],
            'overflow' => [[...$confirmed, 'subscription_version' => '999999999999999999999']],
            'unexpected connection version' => [[...$confirmed, 'connection_version' => 2]],
            'unexpected subscription version' => [[...$confirmed, 'subscription_version' => 2]],
        ];
    }

    public function test_replaying_a_rotation_or_rotating_missing_credentials_does_not_create_a_secret(): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        $this->signIn($actor);
        $data = ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1];
        $this->put($this->rotateUrl($member), $data)->assertSessionHasErrors('version');
        $this->assertDatabaseCount('member_credentials', 0);
        app(MemberCredentialService::class)->create($actor, $member);
        $this->put($this->rotateUrl($member), $data)->assertRedirect();
        $before = $member->fresh()->credential->getAttributes();
        $this->put($this->rotateUrl($member), $data)->assertSessionHasErrors('version');
        $this->assertSame($before, $member->credential->fresh()->getAttributes());
        $this->assertDatabaseCount('member_credential_operations', 2);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_all_management_endpoints_reject_unauthorized_actors(string $state): void
    {
        $member = User::factory()->create();
        $actor = match ($state) {
            'guest' => null,
            'self' => $member,
            'member' => User::factory()->create(),
            'disabled' => User::factory()->admin()->create(['is_active' => false]),
            'stale' => User::factory()->admin()->create(),
        };
        foreach ([['GET', route('members.credentials.show', $member)], ['POST', route('members.credentials.store', $member)], ['PUT', $this->rotateUrl($member)]] as [$method, $url]) {
            if ($actor) {
                $this->signIn($actor);
                if ($state === 'stale') {
                    $this->withSession(['auth_version' => $actor->auth_version + 1]);
                }
            }
            $response = $this->json($method, $url, ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1]);
            $response->assertStatus(in_array($state, ['guest', 'disabled', 'stale']) ? 401 : 403);
        }
        $this->assertDatabaseCount('member_credentials', 0);
        $this->assertDatabaseCount('member_credential_operations', 0);
    }

    public static function unauthorizedActors(): array
    {
        return array_map(fn ($state) => [$state], ['guest', 'self', 'member', 'disabled', 'stale']);
    }

    public function test_admin_targets_missing_targets_and_old_rotation_routes_are_rejected(): void
    {
        $actor = User::factory()->admin()->create();
        $this->signIn($actor);
        $this->get(route('members.credentials.show', $actor))->assertForbidden();
        $this->post(route('members.credentials.store', $actor))->assertForbidden();
        $this->put($this->rotateUrl($actor), ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1])->assertForbidden();
        $this->get('/members/999999/credentials')->assertNotFound();
        $member = User::factory()->create(['name' => '<script>alert(1)</script>']);
        foreach (['subscription', 'connection'] as $kind) {
            $this->put('/members/'.$member->id.'/credentials/'.$kind, ['version' => 1, 'confirm_rotation' => 1])->assertNotFound();
        }
        $this->get(route('members.credentials.show', $member))->assertOk()->assertSee($member->name)->assertDontSee($member->name, false);
        $this->assertDatabaseCount('member_credentials', 0);
    }

    public function test_credentials_in_failed_input_are_not_flashed_and_managed_fields_cannot_be_injected(): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        app(MemberCredentialService::class)->create($actor, $member);
        $this->signIn($actor);
        $this->put($this->rotateUrl($member), ['connection_uuid' => 'injected', 'subscription_token' => 'injected', 'subscription_token_hash' => 'injected', 'password' => 'injected'])
            ->assertSessionHasErrors()->assertSessionMissing('_old_input.connection_uuid')->assertSessionMissing('_old_input.subscription_token')
            ->assertSessionMissing('_old_input.subscription_token_hash')->assertSessionMissing('_old_input.password');
        $this->put($this->rotateUrl($member), ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1, 'connection_uuid' => 'injected', 'subscription_token' => 'injected', 'actor_id' => $member->id, 'user_id' => $actor->id])->assertRedirect();
        $credential = $member->credential->fresh();
        $this->assertNotSame('injected', $credential->connection_uuid);
        $this->assertNotSame('injected', $credential->subscription_token);
        $this->assertSame($actor->id, MemberCredentialOperation::latest('id')->first()->actor_id);
        $this->assertSame($member->id, $credential->user_id);
    }

    #[DataProvider('mutations')]
    public function test_audit_failure_rolls_back_the_whole_mutation(string $mutation): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        if ($mutation === 'rotate') {
            app(MemberCredentialService::class)->create($actor, $member);
        }
        $before = $member->credential?->getAttributes();
        MemberCredentialOperation::creating(fn () => throw new RuntimeException('Audit unavailable'));
        $this->signIn($actor)->withoutExceptionHandling();
        try {
            if ($mutation === 'new_member') {
                $this->post('/members', ['username' => 'rolled_back', 'name' => '回滚', 'password' => 'temporary-password-123', 'password_confirmation' => 'temporary-password-123']);
            } elseif ($mutation === 'create') {
                $this->post(route('members.credentials.store', $member));
            } else {
                $this->put($this->rotateUrl($member), ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1]);
            }
            $this->fail('Audit failure must abort the transaction.');
        } catch (RuntimeException $e) {
            $this->assertSame('Audit unavailable', $e->getMessage());
        }
        $this->assertSame($before, $member->fresh()->credential?->getAttributes());
        $this->assertDatabaseMissing('users', ['username' => 'rolled_back']);
        $this->assertDatabaseCount('member_credential_operations', $mutation === 'rotate' ? 1 : 0);
    }

    public static function mutations(): array
    {
        return [['new_member'], ['create'], ['rotate']];
    }

    public function test_database_references_and_http_routes_protect_credentials_and_history_from_deletion(): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        app(MemberCredentialService::class)->create($actor, $member);
        $this->signIn($actor);
        $this->delete(route('members.credentials.show', $member))->assertStatus(405);
        foreach ([['users', $member->id], ['users', $actor->id], ['member_credentials', $member->credential->id]] as [$table, $id]) {
            $this->assertForeignKeyRestriction($this->assertDatabaseRestricts(
                fn () => DB::table($table)->where('id', $id)->delete(),
                'Referenced data must not be deleted.',
            ));
            $this->assertDatabaseHas($table, ['id' => $id]);
        }
    }

    private function rotateUrl(User $member): string
    {
        return route('members.credentials.reset', $member);
    }

    private function assertSecretsAbsent(MemberCredential $credential, string $content): void
    {
        foreach (['connection_uuid', 'subscription_token', 'subscription_token_hash'] as $field) {
            $this->assertStringNotContainsString($field, $content);
            $this->assertStringNotContainsString($credential->$field, $content);
            $this->assertStringNotContainsString($credential->getRawOriginal($field), $content);
        }
    }
}
