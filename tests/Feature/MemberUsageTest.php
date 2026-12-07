<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MemberUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-16T12:00:00Z'));
    }

    public function test_a_member_sees_only_their_usage_and_cannot_select_another_account(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $assignment = $this->assignment($member, ['plan_name' => '自己的套餐快照']);
        $otherAssignment = $this->assignment($other, ['plan_name' => '其他成员私有套餐', 'quota_bytes' => 150 * MemberAssignment::BYTES_PER_GIB]);
        $before = $assignment->getAttributes();
        $otherBefore = $otherAssignment->getAttributes();
        $settings = SiteResetSetting::findOrFail(1)->getAttributes();
        $this->signIn($member)->get(route('usage', ['member_id' => $other->id, 'user_id' => [$other->id]]))
            ->assertOk()->assertViewHas('isSelf', true)->assertViewHas('usedBytes', 8 * MemberAssignment::BYTES_PER_GIB)
            ->assertViewHas('remainingBytes', 52 * MemberAssignment::BYTES_PER_GIB)
            ->assertSee('我的用量')->assertSee('自己的套餐快照')->assertSee('52.00')
            ->assertSee('3221225472 字节')->assertSee('5368709120 字节')
            ->assertDontSee('其他成员私有套餐')->assertDontSee('管理套餐与额度');
        $this->get(route('members.usage', $other))->assertForbidden();
        $this->get(route('members.usage', $member))->assertForbidden();
        $this->get('/usage/'.$other->id)->assertNotFound();
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertSame($otherBefore, $otherAssignment->fresh()->getAttributes());
        $this->assertSame($settings, SiteResetSetting::findOrFail(1)->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 0);
    }

    #[DataProvider('usageMeters')]
    public function test_usage_meter_matches_finite_quota(array $attributes, string $value): void
    {
        $member = User::factory()->create();
        $this->assignment($member, $attributes);

        $response = $this->signIn($member)->get(route('usage'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//progress[@id="quota-usage" and @max="100" and @value="'.$value.'" and @aria-label="本周期额度使用比例"]')->length);
    }

    public static function usageMeters(): array
    {
        $gib = MemberAssignment::BYTES_PER_GIB;

        return [
            'partial quota' => [[], '13.3'],
            'zero quota' => [['quota_bytes' => 0, 'upload_bytes' => 0, 'download_bytes' => 0], '100'],
            'over quota is capped' => [['quota_bytes' => 7 * $gib], '100'],
        ];
    }

    public function test_unlimited_quota_does_not_show_a_usage_meter(): void
    {
        $member = User::factory()->create();
        $this->assignment($member, ['quota_bytes' => null]);

        $response = $this->signIn($member)->get(route('usage'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);

        $this->assertSame(0, (new \DOMXPath($document))->query('//progress[@id="quota-usage"]')->length);
    }

    public function test_login_and_home_routes_lead_members_to_their_usage(): void
    {
        $member = User::factory()->create(['username' => 'usage_member']);
        $this->followingRedirects()->post('/login', ['username' => 'usage_member', 'password' => 'test-password-123'])
            ->assertOk()->assertSee('我的用量')->assertSee('未分配套餐');
        $this->followRedirects = false;
        $this->get(route('home'))->assertRedirect(route('usage'));
        $this->get(route('account'))->assertOk()->assertSee(route('usage'));
        $this->assertAuthenticatedAs($member);
    }

    #[DataProvider('entitlementStates')]
    public function test_an_admin_sees_correct_balances_and_entitlement_states(array $attributes, bool $enabled, string $status, ?int $remaining): void
    {
        $member = User::factory()->create(['is_active' => $enabled]);
        $assignment = $this->assignment($member, $attributes);
        $before = $assignment->getAttributes();
        $this->signIn(User::factory()->admin()->create())->get(route('members.usage', $member))
            ->assertOk()->assertViewHas('isSelf', false)->assertViewHas('status', $status)
            ->assertViewHas('remainingBytes', $remaining)->assertSee($status)
            ->assertSee('成员权益与用量')->assertSee('管理套餐与额度')
            ->assertSee(route('members.assignment.edit', $member));
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 0);
    }

    public static function entitlementStates(): array
    {
        $gib = MemberAssignment::BYTES_PER_GIB;

        return [
            'available' => [[], true, '分配有效', 52 * $gib],
            'unlimited' => [['quota_bytes' => null], true, '分配有效', null],
            'zero quota' => [['quota_bytes' => 0, 'upload_bytes' => 0, 'download_bytes' => 0], true, '额度已用尽', 0],
            'exact quota' => [['quota_bytes' => 8 * $gib], true, '额度已用尽', 0],
            'over quota' => [['quota_bytes' => 7 * $gib], true, '流量已超额', 0],
            'revoked' => [['revoked_at' => '2026-10-15 00:00:00', 'next_reset_at' => null], true, '分配已撤销', 52 * $gib],
            'expires at exact minute' => [['expires_at' => '2026-10-16 12:00:00'], true, '分配已到期', 52 * $gib],
            'inactive' => [[], false, '账号已停用', 52 * $gib],
            'inactive takes priority over expired' => [['expires_at' => '2026-01-01 00:00:00'], false, '账号已停用', 52 * $gib],
            'expired unlimited' => [['quota_bytes' => null, 'expires_at' => '2026-01-01 00:00:00'], true, '分配已到期', null],
            'maximum quota' => [['quota_bytes' => 2147483647 * $gib], true, '分配有效', 2147483639 * $gib],
            'sub GiB remainder' => [['quota_bytes' => $gib, 'upload_bytes' => $gib - 13, 'download_bytes' => 0], true, '分配有效', 13],
            'large combined counters' => [['upload_bytes' => PHP_INT_MAX, 'download_bytes' => PHP_INT_MAX], true, '流量已超额', 0],
        ];
    }

    public function test_unassigned_members_have_an_honest_empty_state_and_admin_assignment_link(): void
    {
        $member = User::factory()->create();
        $this->signIn($member)->get(route('usage'))->assertOk()->assertSee('未分配套餐')
            ->assertSee('请联系管理员')->assertDontSee('当前已用')->assertDontSee('0.00');
        $this->signIn(User::factory()->admin()->create())->get(route('members.usage', $member))
            ->assertOk()->assertSee('分配套餐')->assertSee(route('members.assignment.edit', $member));
        $this->assertDatabaseCount('member_assignments', 0);
    }

    public function test_plan_updates_reflect_immediately_and_all_numbers_keep_explicit_units(): void
    {
        $member = User::factory()->create();
        $assignment = $this->assignment($member, ['quota_gib' => 1, 'upload_bytes' => MemberAssignment::BYTES_PER_GIB - 13, 'download_bytes' => 0]);
        $assignment->plan->update(['name' => '更新后的套餐名称', 'quota_gib' => 2, 'is_active' => false]);
        $this->signIn($member)->get(route('usage'))->assertOk()->assertSee('更新后的套餐名称')
            ->assertDontSee('个人套餐快照')->assertSee('2.00 GiB')
            ->assertSee('1024³')->assertViewHas('active', true);
    }

    #[DataProvider('resetStates')]
    public function test_reset_rules_dates_and_expiry_use_the_business_timezone_without_changing_data(string $mode, string $default, ?string $next, string $expected): void
    {
        SiteResetSetting::findOrFail(1)->update(['default_reset_mode' => $default]);
        $member = User::factory()->create();
        $assignment = $this->assignment($member, ['reset_mode' => $mode, 'next_reset_at' => $next, 'expires_at' => '2026-11-02 15:59:00']);
        $before = $assignment->getAttributes();
        $this->signIn(User::factory()->admin()->create())->get(route('members.usage', $member))
            ->assertOk()->assertSee($expected)->assertSee('2026-11-02 23:59')->assertSee('2024-01-31 20:34')
            ->assertSee('Asia/Singapore')->assertViewHas('usedBytes', 8 * MemberAssignment::BYTES_PER_GIB);
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 0);
    }

    public static function resetStates(): array
    {
        return [
            ['monthly_first_day', 'monthly_first_day', '2026-10-31 16:00:00', '2026-11-01'],
            ['site_default', 'yearly_first_day', '2026-12-31 16:00:00', '跟随站点默认（每年 1 月 1 日）'],
            ['never', 'monthly_first_day', null, '不自动重置'],
            ['site_default', 'never', null, '不自动重置'],
            ['monthly_assignment_day', 'monthly_first_day', null, '待首次检查'],
            ['yearly_assignment_day', 'monthly_first_day', '2026-10-16 12:00:00', '已到期，待检查'],
        ];
    }

    #[DataProvider('restrictedActors')]
    public function test_guest_inactive_and_invalid_sessions_cannot_read_usage(string $actor): void
    {
        $target = User::factory()->create();
        $assignment = $this->assignment($target);
        $before = $assignment->getAttributes();
        if ($actor !== 'guest') {
            $viewer = User::factory()->admin()->create(['is_active' => $actor !== 'inactive']);
            $this->signIn($viewer);
            if ($actor === 'invalid session') {
                $this->withSession(['auth_version' => $viewer->auth_version - 1]);
            }
        }
        foreach ([route('usage'), route('members.usage', $target)] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->assertSame($before, $assignment->fresh()->getAttributes());
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['inactive'], ['invalid session']];
    }

    public function test_admin_links_use_the_shared_readonly_view_and_admin_accounts_are_not_member_targets(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $this->assignment($member);
        $this->signIn($admin)->get(route('home'))->assertRedirect(route('members.index'));
        $this->get(route('usage'))->assertRedirect(route('members.index'));
        $this->get(route('members.edit', $member))->assertOk()->assertSee(route('members.usage', $member));
        $this->get(route('members.assignment.edit', $member))->assertOk()->assertSee(route('members.usage', $member));
        $this->get(route('members.usage', $admin))->assertForbidden();
        $this->get(route('members.usage', ['member' => 99999]))->assertNotFound();
    }

    public function test_usage_metrics_expose_a_compact_total_layout_hook(): void
    {
        $member = User::factory()->create();
        $this->assignment($member);

        $response = $this->signIn($member)->get(route('usage'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//section[@aria-label="当前已用" and contains(@class, "usage-metric-total")]')->length);
        $this->assertSame(0, $xpath->query('//section[@aria-label="上传" and contains(@class, "usage-metric-total")]')->length);
        $this->assertSame(0, $xpath->query('//section[@aria-label="下载" and contains(@class, "usage-metric-total")]')->length);
    }

    private function assignment(User $member, array $attributes = []): MemberAssignment
    {
        $planName = $attributes['plan_name'] ?? '个人套餐快照';
        $quotaGib = array_key_exists('quota_gib', $attributes)
            ? $attributes['quota_gib']
            : (array_key_exists('quota_bytes', $attributes)
                ? ($attributes['quota_bytes'] === null ? null : intdiv($attributes['quota_bytes'], MemberAssignment::BYTES_PER_GIB))
                : 60);
        $resetMode = $attributes['reset_mode'] ?? ResetMode::MonthlyFirstDay;
        unset($attributes['plan_name'], $attributes['quota_gib'], $attributes['quota_bytes'], $attributes['reset_mode']);

        $plan = Plan::create(['name' => $planName, 'quota_gib' => $quotaGib, 'reset_mode' => $resetMode, 'is_active' => true]);
        $assignment = MemberAssignment::create([
            'user_id' => $member->id, 'plan_id' => $plan->id,
            'assigned_at' => '2024-01-31 12:34:56', 'expires_at' => null,
        ]);
        $assignment->forceFill([
            'upload_bytes' => 3 * MemberAssignment::BYTES_PER_GIB,
            'download_bytes' => 5 * MemberAssignment::BYTES_PER_GIB,
            'next_reset_at' => '2026-10-31 16:00:00', ...$attributes,
        ])->save();

        return $assignment->fresh();
    }
}
