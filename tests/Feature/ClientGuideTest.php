<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseSnapshot;
use Tests\TestCase;

class ClientGuideTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('roles')]
    public function test_signed_in_users_can_read_the_guide_without_creating_business_data(bool $admin): void
    {
        $user = User::factory()->create(['is_admin' => $admin]);
        $before = $this->snapshot();
        $page = $this->signIn($user)->get('https://localhost/help?member_id=999&token=untrusted-input')->assertOk()
            ->assertSee('aria-current="page"', false)->assertSee('Mihomo · v1.19.32 · YAML')->assertSee('sing-box · v1.14.3 · JSON')
            ->assertSee('Quantumult X · v1.9.0 build 965+')->assertSee('v2rayN · v7.14.0 · TXT')
            ->assertDontSee('untrusted-input')->assertDontSee('/api/subscriptions/', false);
        if ($admin) {
            $page->assertSee('https://localhost/members', false)->assertDontSee('https://localhost/subscription', false);
        } else {
            foreach (['mihomo', 'sing-box', 'qx', 'v2rayn'] as $format) {
                $page->assertSee('href="https://localhost/subscription#'.$format.'"', false);
            }
            $this->get('https://localhost/subscription')->assertOk()->assertSee('未分配套餐')
                ->assertSee('href="https://localhost/help"', false);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function roles(): array
    {
        return ['member' => [false], 'admin' => [true]];
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('https://localhost/help')->assertRedirect('https://localhost/login');
    }

    #[DataProvider('blockedSessions')]
    public function test_the_guide_respects_existing_account_and_session_restrictions(array $attributes, bool $stale, string $destination): void
    {
        $this->signIn(User::factory()->create($attributes));
        if ($stale) {
            $this->withSession(['auth_version' => -1]);
        }
        $this->get('https://localhost/help')->assertRedirect('https://localhost/'.$destination);
    }

    public static function blockedSessions(): array
    {
        return [
            'inactive' => [['is_active' => false], false, 'login'],
            'stale session' => [[], true, 'login'],
        ];
    }

    public function test_members_can_read_the_guide_while_using_an_initial_password(): void
    {
        $this->signIn(User::factory()->create(['must_change_password' => true]));

        $this->get('https://localhost/help')->assertOk()
            ->assertSee('Mihomo · v1.19.32 · YAML')
            ->assertSee('sing-box · v1.14.3 · JSON');
    }

    private function snapshot(): array
    {
        return DatabaseSnapshot::take();
    }
}
