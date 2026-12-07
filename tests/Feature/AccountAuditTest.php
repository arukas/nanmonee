<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AccountAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_changes_record_the_real_actor_and_versions_without_password_material(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $secret = 'audit-temporary-password-123';
        $this->post('/members', ['username' => 'audit_member', 'name' => '审计成员', 'password' => $secret, 'password_confirmation' => $secret])->assertRedirect();
        $member = User::where('username', 'audit_member')->sole();
        $created = UserOperation::sole();
        $this->assertNull($created->values_before);
        $this->assertSame($member->id, $created->user->id);
        $this->assertSame($admin->id, $created->actor->id);
        $this->assertSame(['is_admin' => false, 'is_active' => true, 'must_change_password' => true, 'auth_version' => 1], $created->values_after);

        $this->patch(route('members.status', $member), ['is_active' => false])->assertRedirect();
        $this->patch(route('members.status', $member), ['is_active' => true])->assertRedirect();
        $this->put(route('members.password', $member), ['password' => $secret, 'password_confirmation' => $secret])->assertRedirect();
        $this->signIn($member->fresh());
        $this->put('/password', ['current_password' => $secret, 'password' => 'audit-final-password-456', 'password_confirmation' => 'audit-final-password-456'])->assertRedirect();
        $operations = UserOperation::orderBy('id')->get();
        $this->assertSame(['created', 'disabled', 'enabled', 'password_reset', 'password_changed'], $operations->pluck('action')->all());
        foreach ($operations as $index => $operation) {
            $this->assertSame($index + 1, $operation->values_after['auth_version']);
            $this->assertSame($index === 4 ? $member->id : $admin->id, $operation->actor_id);
            $this->assertSame($member->id, $operation->user_id);
            if ($index > 0) {
                $this->assertSame($operations[$index - 1]->values_after, $operation->values_before);
            }
        }
        $stored = json_encode(DB::table('user_operations')->get());
        foreach ([$secret, 'audit-final-password-456', $member->fresh()->password, $member->fresh()->remember_token, 'password_confirmation', 'remember_token', 'subscription_token', 'connection_uuid'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $stored);
        }
        $this->assertTrue(Hash::check('audit-final-password-456', $member->fresh()->password));
        $this->get('/account')->assertOk();
    }

    public function test_local_admin_creation_and_recovery_are_marked_as_local_commands(): void
    {
        foreach (['app:admin audit_owner', 'app:admin audit_owner --reset-password'] as $command) {
            $this->artisan($command)->expectsQuestion('管理员密码', 'audit-owner-password-123')
                ->expectsQuestion('确认密码', 'audit-owner-password-123')->assertSuccessful();
        }
        $operations = UserOperation::orderBy('id')->get();
        $this->assertSame(['admin_created', 'admin_recovered'], $operations->pluck('action')->all());
        $this->assertSame([null, null], $operations->pluck('actor_id')->all());
        $this->assertSame($operations[0]->values_after, $operations[1]->values_before);
        $this->assertSame(2, $operations[1]->values_after['auth_version']);
        $this->assertStringNotContainsString('audit-owner-password-123', $operations->toJson());
    }

    #[DataProvider('mutations')]
    public function test_audit_write_failure_rolls_back_the_whole_account_mutation(string $mutation): void
    {
        $admin = User::factory()->admin()->create(['username' => 'audit_owner']);
        $member = User::factory()->create();
        $before = DB::table('users')->orderBy('id')->get()->toJson();
        $this->signIn($mutation === 'self_password' ? $member : $admin);
        UserOperation::creating(fn () => throw new RuntimeException('forced account audit failure'));
        try {
            if (in_array($mutation, ['admin_create', 'admin_recover'])) {
                try {
                    $this->artisan($mutation === 'admin_create' ? 'app:admin another_owner' : 'app:admin audit_owner --reset-password')
                        ->expectsQuestion('管理员密码', 'audit-new-password-456')->expectsQuestion('确认密码', 'audit-new-password-456')->run();
                    $this->fail('Expected an audit failure.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('forced account audit failure', $exception->getMessage());
                }
            } else {
                $password = ['password' => 'audit-new-password-456', 'password_confirmation' => 'audit-new-password-456'];
                (match ($mutation) {
                    'create' => $this->post('/members', [...$password, 'username' => 'audit_new', 'name' => '新成员']),
                    'status' => $this->patch(route('members.status', $member), ['is_active' => false]),
                    'reset_password' => $this->put(route('members.password', $member), $password),
                    'self_password' => $this->put('/password', [...$password, 'current_password' => 'test-password-123']),
                })->assertStatus(500);
            }
        } finally {
            UserOperation::flushEventListeners();
        }
        $this->assertSame($before, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('user_operations', 0);
        $this->assertDatabaseCount('member_credentials', 0);
        $this->assertDatabaseCount('member_credential_operations', 0);
    }

    public static function mutations(): array
    {
        return array_map(fn ($mutation) => [$mutation], ['create', 'status', 'reset_password', 'self_password', 'admin_create', 'admin_recover']);
    }

    public function test_denied_and_invalid_requests_do_not_create_success_audits(): void
    {
        $member = User::factory()->create();
        $this->signIn($member);
        $this->patch(route('members.status', $member), ['is_active' => false])->assertForbidden();
        $this->put('/password', ['current_password' => 'wrong', 'password' => 'new-valid-password-123', 'password_confirmation' => 'new-valid-password-123'])->assertSessionHasErrors();
        $this->signIn(User::factory()->admin()->create());
        $this->post('/members', [])->assertSessionHasErrors();
        $this->patch(route('members.status', $member), ['is_active' => 'invalid'])->assertSessionHasErrors();
        $this->assertDatabaseCount('user_operations', 0);
    }
}
