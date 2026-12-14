<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MemberManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_navigation_keeps_only_list_filters_across_sections(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create(['name' => '分组 & 0']);
        User::factory()->count(15)->create(['name' => $member->name]);
        $context = ['q' => $member->name, 'page' => 2];
        $params = ['member' => $member, ...$context];
        $extra = ['return_url' => 'https://outside.invalid/', 'token' => 'unexpected-key'];
        $this->get(route('members.index', $context + $extra))->assertOk()
            ->assertSee(route('members.edit', $params))->assertSee(route('members.create', $context))
            ->assertDontSee('outside.invalid')->assertDontSee('unexpected-key');
        $routes = ['members.edit', 'members.assignment.edit', 'members.usage', 'members.credentials.show'];
        foreach ($routes as $current) {
            $response = $this->get(route($current, $params + $extra))->assertOk()
                ->assertSee(route('members.index', $context))->assertDontSee('outside.invalid')->assertDontSee('unexpected-key');
            foreach ($routes as $route) {
                $response->assertSee(route($route, $params));
            }
            $this->assertMatchesRegularExpression('/href="'.preg_quote(e(route($current, $params)), '/').'"\s+aria-current="page"/', $response->getContent());
        }
        $this->get(route('members.edit', ['member' => $member, 'q' => ['invalid'], 'page' => -1]))
            ->assertOk()->assertSee('href="'.route('members.usage', $member).'"', false)->assertDontSee('q%5B')->assertDontSee('page=-1');
    }

    public function test_member_actions_return_to_local_sections_and_overview_omits_secrets(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $params = ['member' => $member, 'q' => '0', 'page' => 3];
        $plan = Plan::create(['name' => '月度测试', 'quota_gib' => 20, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);
        $this->get(route('members.assignment.edit', $params))->assertOk()->assertSee(route('members.assignment.update', $params));
        $this->put(route('members.assignment.update', $params), [
            'plan_id' => $plan->id, 'business_timezone' => SiteResetSetting::findOrFail(1)->business_timezone,
        ])->assertRedirect(route('members.assignment.edit', $params));
        $this->post(route('members.credentials.store', $params))->assertRedirect(route('members.credentials.show', $params));
        $this->get(route('members.edit', $params))->assertOk()->assertSee('月度测试')->assertSee('20.00')->assertSee('已生成')
            ->assertDontSee($member->credential->subscription_token)->assertDontSee($member->credential->connection_uuid)
            ->assertSee(route('members.status', $params))->assertSee(route('members.password', $params));
        $page = $this->followingRedirects()->from(route('members.edit', $params))->put(route('members.password', $params), ['password' => 'short'])
            ->assertOk()->assertViewHas('errors', fn ($errors) => $errors->has('password'));
        $this->followRedirects = false;
        $this->assertMatchesRegularExpression('/<details[^>]+member-sensitive"\s+open\b/', $page->getContent());
        $this->from('https://outside.invalid/')->patch(route('members.status', $params), ['is_active' => false])
            ->assertRedirect(route('members.edit', $params));
        $this->put(route('members.password', $params), ['password' => 'temporary-password-123', 'password_confirmation' => 'temporary-password-123'])
            ->assertRedirect(route('members.edit', $params))->assertSessionHasNoErrors();
    }

    public function test_token_view_returns_to_masked_credentials_without_replaying_post(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $params = ['member' => $member, 'q' => 'demo', 'page' => 2];
        $this->post(route('members.credentials.store', $params))->assertRedirect(route('members.credentials.show', $params));
        $this->post('https://localhost'.route('members.credentials.tokens', $params, false))
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('隐藏订阅令牌')
            ->assertSee(route('members.credentials.show', $params, false))->assertSee(route('members.edit', $params, false))
            ->assertDontSee('confirm_rotation')->assertDontSee($member->credential->connection_uuid);
        $this->get(route('members.credentials.show', $params))->assertOk()->assertSee('confirm_rotation')
            ->assertDontSee($member->credential->subscription_token)->assertSee(route('members.credentials.reset', $params));
    }

    public function test_member_table_has_mobile_card_labels_and_actions(): void
    {
        $member = User::factory()->create(['name' => '移动成员']);
        $this->signIn(User::factory()->admin()->create());

        $response = $this->get('/members')->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//table[contains(@class, "table-cards")]//th[@scope="row"]//strong[text()="移动成员"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="套餐"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="到期时间"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="账号状态"]')->length);
        $this->assertSame(1, $xpath->query('//a[@aria-label="管理 移动成员" and @href="'.route('members.edit', $member).'"]')->length);
    }

    public function test_member_list_displays_bound_plan_and_expiry_in_business_timezone(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'Asia/Singapore']);
        $plan = Plan::create(['name' => '月度 200G', 'quota_gib' => 200, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);

        $unassigned = User::factory()->create(['name' => '未分配成员']);
        $permanent = User::factory()->create(['name' => '长期成员']);
        $active = User::factory()->create(['name' => '有效成员']);
        $expired = User::factory()->create(['name' => '到期成员']);
        $revoked = User::factory()->create(['name' => '撤销成员']);

        MemberAssignment::forceCreate([
            'user_id' => $permanent->id, 'plan_id' => $plan->id,
            'upload_bytes' => 0, 'download_bytes' => 0, 'assigned_at' => now(), 'expires_at' => null,
        ]);
        MemberAssignment::forceCreate([
            'user_id' => $active->id, 'plan_id' => $plan->id,
            'upload_bytes' => 0, 'download_bytes' => 0, 'assigned_at' => now(),
            'expires_at' => \Carbon\CarbonImmutable::parse('2026-12-31 16:30:00', 'UTC'),
        ]);
        MemberAssignment::forceCreate([
            'user_id' => $expired->id, 'plan_id' => $plan->id,
            'upload_bytes' => 0, 'download_bytes' => 0, 'assigned_at' => now()->subMonth(),
            'expires_at' => \Carbon\CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
        ]);
        MemberAssignment::forceCreate([
            'user_id' => $revoked->id, 'plan_id' => $plan->id,
            'upload_bytes' => 0, 'download_bytes' => 0, 'assigned_at' => now()->subMonth(),
            'expires_at' => \Carbon\CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'), 'revoked_at' => now(),
        ]);

        $this->signIn(User::factory()->admin()->create());

        $this->get(route('members.index'))
            ->assertOk()
            ->assertSee('到期时间（Asia/Singapore）')
            ->assertSee($unassigned->name)
            ->assertSee('未分配')
            ->assertSee('月度 200G')
            ->assertSee('长期有效')
            ->assertSee('2027-01-01 00:30')
            ->assertSee('2026-12-01 08:00')
            ->assertSee('已到期')
            ->assertSee('已撤销');
    }

    public function test_an_admin_can_issue_a_member_account_without_granting_privileged_fields(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $response = $this->post('/members', [
            'username' => 'xiaolin',
            'name' => '小林',
            'password' => 'temporary-password-123',
            'password_confirmation' => 'temporary-password-123',
            'is_admin' => true,
            'is_active' => false,
            'must_change_password' => false,
            'auth_version' => 99,
        ]);

        $member = User::where('username', 'xiaolin')->firstOrFail();
        $response->assertRedirect(route('members.edit', $member));
        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'is_admin' => false,
            'is_active' => true,
            'must_change_password' => true,
            'auth_version' => 1,
        ]);
        $this->assertTrue(Hash::check('temporary-password-123', $member->password));
        $this->get(route('members.edit', $member))->assertOk()->assertDontSee('temporary-password-123');
    }

    public function test_issued_initial_passwords_are_at_least_eight_characters_and_revealable(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->get('/members/create')->assertOk()
            ->assertSee('data-password-toggle', false)
            ->assertSee('aria-label="显示密码"', false);

        $this->post('/members', [
            'username' => 'short_password',
            'name' => '短密码成员',
            'password' => '1234567',
            'password_confirmation' => '1234567',
        ])->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['username' => 'short_password']);

        $this->post('/members', [
            'username' => 'eight_password',
            'name' => '八字密码成员',
            'password' => '12345678',
            'password_confirmation' => '12345678',
        ])->assertRedirect();

        $member = User::where('username', 'eight_password')->sole();
        $this->assertTrue(Hash::check('12345678', $member->password));
        $this->assertTrue($member->must_change_password);
        $this->get(route('members.edit', $member))->assertOk()->assertSee('data-password-toggle', false);
    }

    public function test_account_names_are_validated_and_unique(): void
    {
        $member = User::factory()->create(['username' => 'existing']);
        $this->signIn(User::factory()->admin()->create());
        $data = [
            'name' => '新成员',
            'password' => 'temporary-password-123',
            'password_confirmation' => 'temporary-password-123',
        ];

        $this->post('/members', ['username' => $member->username, ...$data])->assertSessionHasErrors('username');
        $this->post('/members', ['username' => 'Invalid Account', ...$data])->assertSessionHasErrors('username');
        $this->assertDatabaseCount('users', 2);
    }

    public function test_hash_shaped_passwords_are_treated_as_plain_text_when_creating_and_resetting_members(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $password = Hash::make('x');

        $this->post('/members', [
            'username' => 'hash_member',
            'name' => '哈希格式密码成员',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect();

        $member = User::where('username', 'hash_member')->firstOrFail();
        $this->assertTrue(Hash::check($password, $member->password));
        $this->assertFalse(Hash::check('x', $member->password));

        $resetPassword = Hash::make('y');
        $this->put(route('members.password', $member), [
            'password' => $resetPassword,
            'password_confirmation' => $resetPassword,
        ])->assertRedirect();

        $this->assertTrue(Hash::check($resetPassword, $member->fresh()->password));
        $this->assertFalse(Hash::check('y', $member->fresh()->password));
    }

    public function test_a_member_cannot_access_or_modify_any_member_management_route(): void
    {
        $member = User::factory()->create();
        $target = User::factory()->create();
        $this->signIn($member);

        $this->get('/members')->assertForbidden();
        $this->get('/members/create')->assertForbidden();
        $this->get(route('members.edit', $target))->assertForbidden();
        $this->post('/members', [])->assertForbidden();
        $this->patch(route('members.status', $target), ['is_active' => false])->assertForbidden();
        $this->put(route('members.password', $target), [])->assertForbidden();

        $this->assertDatabaseCount('users', 2);
        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_administrators_cannot_disable_or_reset_administrator_accounts(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $this->signIn($admin);

        $this->get(route('members.edit', $admin))->assertForbidden();
        $this->get(route('members.edit', $otherAdmin))->assertForbidden();
        $this->patch(route('members.status', $admin), ['is_active' => false])->assertForbidden();
        $this->patch(route('members.status', $otherAdmin), ['is_active' => false])->assertForbidden();
        $this->put(route('members.password', $otherAdmin), [])->assertForbidden();

        $this->assertTrue($admin->fresh()->is_active);
        $this->assertTrue($otherAdmin->fresh()->is_active);
    }

    public function test_disabling_and_re_enabling_an_account_does_not_restore_old_sessions(): void
    {
        $member = User::factory()->create();
        $oldVersion = $member->auth_version;
        $this->signIn(User::factory()->admin()->create());

        $this->patch(route('members.status', $member), ['is_active' => false])->assertRedirect();
        $this->assertFalse($member->fresh()->is_active);
        $this->patch(route('members.status', $member), ['is_active' => true])->assertRedirect();
        $this->assertTrue($member->fresh()->is_active);

        $this->signIn($member->fresh())->withSession(['auth_version' => $oldVersion]);
        $this->get('/account')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_resetting_a_password_revokes_sessions_and_marks_a_new_initial_password(): void
    {
        $member = User::factory()->create();
        $oldVersion = $member->auth_version;
        $this->signIn(User::factory()->admin()->create());

        $this->from(route('members.edit', $member))->put(route('members.password', $member), [
            'password' => 'reset-password-123',
            'password_confirmation' => 'reset-password-123',
        ])->assertRedirect(route('members.edit', $member));

        $this->assertTrue($member->fresh()->must_change_password);
        $this->assertTrue(Hash::check('reset-password-123', $member->fresh()->password));
        $this->assertFalse(Hash::check('test-password-123', $member->fresh()->password));

        $this->signIn($member->fresh())->withSession(['auth_version' => $oldVersion]);
        $this->getJson('/account')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_member_lists_can_be_searched_and_do_not_include_administrators(): void
    {
        $admin = User::factory()->admin()->create(['username' => 'admin_match']);
        User::factory()->create(['username' => 'match', 'name' => '小林']);
        User::factory()->create(['username' => 'other', 'name' => '其他成员']);
        $this->signIn($admin);

        $this->get('/members?q=match')->assertOk()
            ->assertSee('小林')->assertDontSee('其他成员')
            ->assertSee('<search>', false)
            ->assertSee('<div class="table-scroll" tabindex="0" role="region" aria-label="成员表格，可横向滚动">', false)
            ->assertViewHas('members', fn ($members) => $members->total() === 1);
        $this->get('/members?q=小林')->assertOk()->assertSee('match');
        $this->get('/members/create')->assertOk();
    }

    public function test_member_lists_are_paginated(): void
    {
        User::factory()->count(16)->create();
        $this->signIn(User::factory()->admin()->create());

        $this->get('/members')->assertOk()->assertSee('下一页');
        $this->get('/members?page=2')->assertOk()->assertSee('上一页')
            ->assertViewHas('members', fn ($members) => $members->count() === 1);
    }
}
