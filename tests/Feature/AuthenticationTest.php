<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitors_are_sent_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/login')->assertOk()->assertSee('管理员配发的账号');
        $this->get('/members')->assertRedirect(route('login'));
    }

    public function test_members_can_log_in_with_their_username_and_log_out(): void
    {
        $member = User::factory()->create(['username' => 'xiaolin']);

        $this->post('/login', ['username' => 'XIAOLIN', 'password' => 'test-password-123'])
            ->assertRedirect(route('home'))
            ->assertSessionHas('auth_version', $member->auth_version);

        $this->assertAuthenticatedAs($member);
        $this->get('/account')->assertOk()->assertSee('xiaolin')
            ->assertSee('<a class="skip-link" href="#page-title">跳到主要内容</a>', false)
            ->assertSee('<h1 id="page-title" tabindex="-1">我的账号</h1>', false);
        $this->post('/logout')->assertRedirect(route('login'))->assertSessionMissing('auth_version');
        $this->assertGuest();
    }

    public function test_disabled_accounts_cannot_log_in(): void
    {
        User::factory()->create(['username' => 'disabled', 'is_active' => false]);

        $this->post('/login', ['username' => 'disabled', 'password' => 'test-password-123'])
            ->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['username' => 'unknown', 'password' => 'wrong-password'])
                ->assertSessionHasErrors('username');
        }

        $this->post('/login', ['username' => 'unknown', 'password' => 'wrong-password'])
            ->assertTooManyRequests();
    }

    public function test_members_may_keep_the_initial_password_and_change_it_later(): void
    {
        $member = User::factory()->create(['must_change_password' => true]);

        $this->post('/login', ['username' => $member->username, 'password' => 'test-password-123'])
            ->assertRedirect(route('home'));
        $this->get('/account')->assertOk()->assertSee('你正在使用管理员配发的初始密码');
        $this->getJson('/account')->assertOk();
        $this->get('/password')->assertOk()->assertSee('可以现在设置自己的密码')->assertSee('暂不修改');

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => 'my-new-password-123',
            'password_confirmation' => 'my-new-password-123',
        ])->assertRedirect(route('home'));

        $this->assertFalse($member->fresh()->must_change_password);
        $this->assertTrue(Hash::check('my-new-password-123', $member->fresh()->password));
        $this->get('/account')->assertOk()->assertDontSee('你正在使用管理员配发的初始密码');
    }

    public function test_password_minimum_length_is_eight_characters(): void
    {
        $member = User::factory()->create();
        $this->signIn($member);

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => '1234567',
            'password_confirmation' => '1234567',
        ])->assertSessionHasErrors('password');

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => '12345678',
            'password_confirmation' => '12345678',
        ])->assertRedirect(route('home'));

        $this->assertTrue(Hash::check('12345678', $member->fresh()->password));
    }

    public function test_changing_password_revokes_other_sessions_and_keeps_the_current_one(): void
    {
        $member = User::factory()->create();
        $oldVersion = $member->auth_version;
        $this->signIn($member);

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => 'my-new-password-123',
            'password_confirmation' => 'my-new-password-123',
        ])->assertSessionHas('auth_version', $oldVersion + 1);
        $this->get('/account')->assertOk();

        $this->withSession(['auth_version' => $oldVersion])->get('/account')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_changing_password_requires_the_current_password(): void
    {
        $member = User::factory()->create();
        $this->signIn($member);

        $this->put('/password', [
            'current_password' => 'incorrect-password',
            'password' => 'my-new-password-123',
            'password_confirmation' => 'my-new-password-123',
        ])->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('test-password-123', $member->fresh()->password));
    }

    public function test_hash_shaped_passwords_are_treated_as_plain_text_when_changing_passwords(): void
    {
        $member = User::factory()->create();
        $password = Hash::make('x');
        $this->signIn($member);

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect(route('home'));

        $this->assertTrue(Hash::check($password, $member->fresh()->password));
        $this->assertFalse(Hash::check('x', $member->fresh()->password));
        $this->get('/account')->assertOk();
    }

    public function test_password_change_does_not_overwrite_a_concurrent_administrator_reset(): void
    {
        $member = User::factory()->create();
        $oldVersion = $member->auth_version;
        $resetPassword = 'admin-reset-password-123';
        $resetHash = Hash::make($resetPassword);
        $newPassword = 'member-new-password-123';
        $hasher = Hash::driver();
        $this->signIn($member);

        Hash::partialMock()->shouldReceive('driver')->andReturn($hasher);
        Hash::shouldReceive('make')->with($newPassword)->once()
            ->andReturnUsing(function (string $password) use ($member, $resetHash, $hasher): string {
                User::whereKey($member->id)->increment('auth_version', 1, [
                    'password' => $resetHash,
                    'must_change_password' => true,
                ]);

                return $hasher->make($password);
            });

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertSessionHasErrors('current_password');

        $this->assertSame($oldVersion + 1, $member->fresh()->auth_version);
        $this->assertTrue($member->fresh()->must_change_password);
        $this->assertTrue(Hash::check($resetPassword, $member->fresh()->password));
        $this->assertFalse(Hash::check($newPassword, $member->fresh()->password));
        $this->assertDatabaseCount('user_operations', 0);
        $this->actingAs($member->fresh())->get('/account')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[DataProvider('invalidPasswords')]
    public function test_password_validation_rejects_unsafe_values_without_flashing_secrets(string $password): void
    {
        $member = User::factory()->create();
        $this->signIn($member);

        $this->put('/password', [
            'current_password' => 'test-password-123',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation')
            ->assertSessionMissing('_old_input.current_password');

        $this->assertTrue(Hash::check('test-password-123', $member->fresh()->password));
    }

    public static function invalidPasswords(): array
    {
        return [
            'too short' => ['short'],
            'seven characters' => ['1234567'],
            'same as current' => ['test-password-123'],
            'too many bytes' => [str_repeat('密', 25)],
            'null byte' => ["new-password\0-123"],
        ];
    }

    public function test_registration_and_email_recovery_routes_do_not_exist(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register')->assertNotFound();
        $this->get('/forgot-password')->assertNotFound();
        $this->post('/forgot-password')->assertNotFound();
    }
}
