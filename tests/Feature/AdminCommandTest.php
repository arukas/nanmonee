<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_can_be_created_with_a_hidden_password_prompt(): void
    {
        $this->artisan('app:admin owner --name=Owner')
            ->expectsQuestion('管理员密码', 'owner-password-123')
            ->expectsQuestion('确认密码', 'owner-password-123')
            ->expectsOutput('管理员已创建。')
            ->assertSuccessful();

        $admin = User::where('username', 'owner')->firstOrFail();
        $this->assertTrue($admin->is_admin);
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Hash::check('owner-password-123', $admin->password));
    }

    public function test_an_administrator_can_be_recovered_and_old_sessions_are_revoked(): void
    {
        $admin = User::factory()->admin()->create([
            'username' => 'owner',
            'is_active' => false,
            'must_change_password' => true,
        ]);

        $this->artisan('app:admin owner --reset-password')
            ->expectsQuestion('管理员密码', 'recovered-password-123')
            ->expectsQuestion('确认密码', 'recovered-password-123')
            ->assertSuccessful();

        $this->assertTrue($admin->fresh()->is_active);
        $this->assertFalse($admin->fresh()->must_change_password);
        $this->assertSame(2, $admin->fresh()->auth_version);
        $this->assertTrue(Hash::check('recovered-password-123', $admin->fresh()->password));
    }

    public function test_the_command_never_promotes_an_existing_member_to_administrator(): void
    {
        $member = User::factory()->create(['username' => 'member']);

        $this->artisan('app:admin member --reset-password')->assertFailed();

        $this->assertFalse($member->fresh()->is_admin);
        $this->assertTrue(Hash::check('test-password-123', $member->fresh()->password));
    }

    public function test_hash_shaped_passwords_are_treated_as_plain_text_when_creating_and_recovering_administrators(): void
    {
        $password = Hash::make('x');

        $this->artisan('app:admin hash_admin')
            ->expectsQuestion('管理员密码', $password)
            ->expectsQuestion('确认密码', $password)
            ->assertSuccessful();

        $admin = User::where('username', 'hash_admin')->firstOrFail();
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertFalse(Hash::check('x', $admin->password));

        $resetPassword = Hash::make('y');
        $this->artisan('app:admin hash_admin --reset-password')
            ->expectsQuestion('管理员密码', $resetPassword)
            ->expectsQuestion('确认密码', $resetPassword)
            ->assertSuccessful();

        $this->assertTrue(Hash::check($resetPassword, $admin->fresh()->password));
        $this->assertFalse(Hash::check('y', $admin->fresh()->password));
    }

    public function test_invalid_passwords_do_not_create_accounts(): void
    {
        $this->artisan('app:admin owner')
            ->expectsQuestion('管理员密码', 'short')
            ->expectsQuestion('确认密码', 'short')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }
}
