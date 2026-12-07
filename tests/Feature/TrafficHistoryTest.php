<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\Node;
use App\Models\Vps;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\TrafficDailyUsage;
use App\Models\User;
use App\Services\MemberAssignmentService;
use App\Services\TrafficAccounting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrafficHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $member;
    private User $other;
    private Node $node;
    private Node $otherNode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-01T00:30:00Z'));
        $this->admin = User::factory()->admin()->create();
        $this->member = User::factory()->create(['name' => '自己的名字']);
        $this->other = User::factory()->create(['name' => '其他成员的秘密名字', 'is_active' => false]);
        $this->node = $this->node('节点甲');
        $this->otherNode = $this->node('节点乙', false);
        $this->daily($this->member, $this->node, '2026-10-31', 7, 11);
        $this->daily($this->member, $this->otherNode, '2026-11-01', 13, 17);
        $this->daily($this->other, $this->node, '2026-11-01', 19, 23);
        $this->daily($this->other, $this->node, '2026-09-01', 1000, 2000);
    }

    public function test_a_member_only_sees_own_daily_history_even_without_a_current_assignment(): void
    {
        $before = $this->snapshot();
        $response = $this->signIn($this->member)->get(route('traffic.history', ['member_id' => $this->other->id]));
        $response->assertOk()->assertSee('我的历史流量')->assertSee('48 字节')
            ->assertDontSee('其他成员的秘密名字')->assertDontSee($this->other->username)
            ->assertDontSee('节点甲')->assertDontSee('节点乙')->assertDontSee('成员汇总')->assertDontSee('节点汇总')
            ->assertDontSee('name="user_id"', false)->assertDontSee('name="node_id"', false)
            ->assertViewHas('totals', ['upload_bytes' => '20', 'download_bytes' => '28', 'total_bytes' => '48'])
            ->assertViewHas('tables', fn ($tables) => $tables['daily']->total() === 2 && $tables['members']->isEmpty() && $tables['nodes']->isEmpty());
        $this->get(route('usage'))->assertOk()->assertSee(route('traffic.history'));
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('forbiddenMemberFilters')]
    public function test_members_cannot_request_administrative_filters(string $field): void
    {
        $this->signIn($this->member)->getJson(route('traffic.history', [$field => $field === 'user_id' ? $this->other->id : $this->node->id]))
            ->assertUnprocessable()->assertJsonValidationErrors($field)->assertDontSee('其他成员的秘密名字');
    }

    public static function forbiddenMemberFilters(): array
    {
        return [['user_id'], ['node_id']];
    }

    public function test_admin_totals_and_all_breakdowns_share_the_range_and_include_inactive_entities(): void
    {
        $plan = Plan::create(['name' => '历史测试模板', 'quota_gib' => null, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        MemberAssignment::forceCreate(['user_id' => $this->member->id, 'plan_id' => $plan->id,
            'assigned_at' => now(), 'upload_bytes' => 9000, 'download_bytes' => 8000]);
        $before = $this->snapshot();
        $this->signIn($this->admin)->get(route('traffic.history'))->assertOk()
            ->assertSee('历史流量与汇总')->assertSee('其他成员的秘密名字')->assertSee('节点乙')
            ->assertViewHas('start', '2026-10-26')->assertViewHas('end', '2026-11-01')
            ->assertViewHas('totals', ['upload_bytes' => '39', 'download_bytes' => '51', 'total_bytes' => '90'])
            ->assertViewHas('tables', function ($tables) {
                $this->assertSame(['2026-11-01', '2026-10-31'], array_column($tables['daily']->items(), 'label'));
                $this->assertSame(['72', '18'], array_column($tables['daily']->items(), 'total_bytes'));
                $this->assertSame(['48', '42'], array_column($tables['members']->items(), 'total_bytes'));
                $this->assertSame(['60', '30'], array_column($tables['nodes']->items(), 'total_bytes'));

                return true;
            });
        $this->get(route('members.usage', $this->member))->assertOk()->assertSee(route('traffic.history', ['user_id' => $this->member->id]));
        $this->get(route('nodes.edit', $this->node))->assertOk()->assertSee(route('traffic.history', ['node_id' => $this->node->id]));
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('adminFilters')]
    public function test_admin_filters_apply_to_every_total_and_breakdown(bool $member, bool $node, string $up, string $down): void
    {
        $filters = [];
        if ($member) {
            $filters['user_id'] = $this->member->id;
        }
        if ($node) {
            $filters['node_id'] = $this->node->id;
        }
        $this->signIn($this->admin)->get(route('traffic.history', $filters))->assertOk()
            ->assertViewHas('totals', ['upload_bytes' => $up, 'download_bytes' => $down, 'total_bytes' => (string) ((int) $up + (int) $down)])
            ->assertViewHas('tables', function ($tables) use ($up, $down) {
                foreach ($tables as $rows) {
                    $this->assertSame((int) $up, array_sum(array_column($rows->items(), 'upload_bytes')));
                    $this->assertSame((int) $down, array_sum(array_column($rows->items(), 'download_bytes')));
                }

                return true;
            });
    }

    public static function adminFilters(): array
    {
        return [[true, false, '20', '28'], [false, true, '26', '34'], [true, true, '7', '11']];
    }

    #[DataProvider('dateRanges')]
    public function test_ranges_are_inclusive_and_use_the_saved_business_date(array $filters, string $start, string $end): void
    {
        TrafficDailyUsage::query()->delete();
        $from = CarbonImmutable::parse($start);
        $to = CarbonImmutable::parse($end);
        $dates = array_unique([$from->subDay()->toDateString(), $start, $end, $to->addDay()->toDateString()]);
        foreach ($dates as $date) {
            $this->daily($this->member, $this->node, $date, 1, 2);
        }
        $expected = $start === $end ? '3' : '6';
        $this->signIn($this->member)->get(route('traffic.history', $filters))->assertOk()
            ->assertViewHas('start', $start)->assertViewHas('end', $end)
            ->assertViewHas('totals', fn ($totals) => $totals['total_bytes'] === $expected);
    }

    public static function dateRanges(): array
    {
        return [
            [[], '2026-10-26', '2026-11-01'],
            [['range' => 'recent30'], '2026-10-03', '2026-11-01'],
            [['range' => 'month', 'month' => '2024-02'], '2024-02-01', '2024-02-29'],
            [['range' => 'month', 'month' => '2025-02'], '2025-02-01', '2025-02-28'],
            [['range' => 'custom', 'start' => '2026-09-01', 'end' => '2026-11-01'], '2026-09-01', '2026-11-01'],
            [['range' => 'custom', 'start' => '2026-10-31', 'end' => '2026-10-31'], '2026-10-31', '2026-10-31'],
        ];
    }

    public function test_business_timezone_sets_today_but_does_not_reassign_historical_dates(): void
    {
        $before = $this->snapshot();
        $this->signIn($this->member)->get(route('traffic.history'))->assertViewHas('end', '2026-11-01');
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'Pacific/Honolulu']);
        $this->get(route('traffic.history'))->assertOk()->assertViewHas('end', '2026-10-31')
            ->assertViewHas('totals', fn ($totals) => $totals['total_bytes'] === '18');
        $this->get(route('traffic.history', ['range' => 'custom', 'start' => '2026-11-01', 'end' => '2026-11-01']))
            ->assertOk()->assertViewHas('totals', fn ($totals) => $totals['total_bytes'] === '30');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_exact_integer_sums_survive_cross_node_and_upload_download_overflow(): void
    {
        TrafficDailyUsage::query()->delete();
        foreach ([$this->node, $this->otherNode] as $node) {
            $this->daily($this->member, $node, '2026-11-01', PHP_INT_MAX, PHP_INT_MAX);
        }
        $this->signIn($this->admin)->get(route('traffic.history'))->assertOk()
            ->assertSee('18446744073709551614 字节')->assertSee('36893488147419103228 字节')
            ->assertViewHas('totals', ['upload_bytes' => '18446744073709551614', 'download_bytes' => '18446744073709551614', 'total_bytes' => '36893488147419103228'])
            ->assertViewHas('tables', fn ($tables) => $tables['daily'][0]['total_bytes'] === '36893488147419103228'
                && $tables['members'][0]['total_bytes'] === '36893488147419103228' && $tables['nodes'][0]['total_bytes'] === '18446744073709551614');
    }

    public function test_pagination_keeps_filters_and_totals_for_the_whole_range(): void
    {
        TrafficDailyUsage::query()->delete();
        foreach (range(1, 31) as $day) {
            $this->daily($this->member, $this->node, sprintf('2026-10-%02d', $day), 1, 2);
        }
        $filters = ['range' => 'month', 'month' => '2026-10', 'user_id' => $this->member->id, 'node_id' => $this->node->id];
        $this->signIn($this->admin)->get(route('traffic.history', [...$filters, 'daily_page' => 2]))->assertOk()
            ->assertViewHas('totals', ['upload_bytes' => '31', 'download_bytes' => '62', 'total_bytes' => '93'])
            ->assertViewHas('tables', function ($tables) use ($filters) {
                $daily = $tables['daily'];
                $this->assertCount(15, $daily);
                $this->assertSame(31, $daily->total());
                $this->assertSame('2026-10-16', $daily[0]['label']);
                parse_str(parse_url($daily->nextPageUrl(), PHP_URL_QUERY), $query);
                $this->assertEquals([...$filters, 'daily_page' => 3], $query);
                $this->assertSame('93', $tables['members'][0]['total_bytes']);
                $this->assertSame('93', $tables['nodes'][0]['total_bytes']);

                return true;
            });
    }

    public function test_member_and_node_breakdowns_paginate_independently(): void
    {
        TrafficDailyUsage::query()->delete();
        foreach (range(1, 16) as $index) {
            $this->daily(User::factory()->create(), $this->node('节点'.$index), '2026-11-01', 1, 2);
        }
        $this->signIn($this->admin)->get(route('traffic.history', ['members_page' => 2]))->assertOk()
            ->assertViewHas('totals', fn ($totals) => $totals['total_bytes'] === '48')
            ->assertViewHas('tables', fn ($tables) => $tables['members']->count() === 1 && $tables['members']->total() === 16
                && $tables['nodes']->count() === 15 && $tables['daily']->count() === 1);
    }

    public function test_empty_ranges_show_zero_confirmed_bytes_and_no_fabricated_rows(): void
    {
        $this->signIn($this->admin)->get(route('traffic.history', ['range' => 'month', 'month' => '2020-01']))->assertOk()
            ->assertSee('此范围暂无已入账流量')->assertSee('0 字节')
            ->assertViewHas('totals', ['upload_bytes' => '0', 'download_bytes' => '0', 'total_bytes' => '0'])
            ->assertViewHas('tables', fn ($tables) => $tables['daily']->total() === 0 && $tables['members']->total() === 0 && $tables['nodes']->total() === 0);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected_without_changing_history(array $filters, string $error): void
    {
        $before = $this->snapshot();
        $this->signIn($this->admin)->getJson(route('traffic.history', $filters))->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidFilters(): array
    {
        return [
            [['range' => 'all'], 'range'], [['range' => ['month']], 'range'],
            [['range' => 'month'], 'month'], [['range' => 'month', 'month' => '2026-13'], 'month'],
            [['range' => 'month', 'month' => '2026-2'], 'month'],
            [['range' => 'custom'], 'start'],
            [['range' => 'custom', 'start' => '2026-02-29', 'end' => '2026-03-01'], 'start'],
            [['range' => 'custom', 'start' => '2026-11-02', 'end' => '2026-11-01'], 'end'],
            [['range' => 'custom', 'start' => ['2026-11-01'], 'end' => '2026-11-01'], 'start'],
            [['range' => 'custom', 'start' => '2026-11-01', 'end' => '2026-11-01 12:00'], 'end'],
            [['user_id' => 1], 'user_id'], [['user_id' => 999999], 'user_id'],
            [['user_id' => [2]], 'user_id'], [['node_id' => '1 OR 1=1'], 'node_id'],
            [['node_id' => 999999], 'node_id'], [['daily_page' => 0], 'daily_page'],
            [['members_page' => [1]], 'members_page'], [['nodes_page' => '999999999999999999999999'], 'nodes_page'],
        ];
    }

    public function test_unused_date_fields_are_ignored_and_html_validation_has_a_safe_return_page(): void
    {
        $this->signIn($this->admin)->get(route('traffic.history', ['range' => 'recent7', 'month' => 'invalid', 'start' => 'bad', 'end' => 'bad']))
            ->assertOk()->assertViewHas('end', '2026-11-01');
        $this->get(route('traffic.history', ['range' => 'month', 'month' => 'invalid']))
            ->assertRedirect(route('traffic.history'));
        $this->get(route('traffic.history'))->assertOk()->assertViewHas('errors', fn ($errors) => $errors->has('month'))
            ->assertSee('请填写有效月份')->assertDontSee('区间总用量')->assertDontSee('每日流量');
    }

    public function test_invalid_filters_can_be_rendered_again_after_html_validation(): void
    {
        $this->signIn($this->admin);
        foreach ([['user_id' => [$this->member->id]], ['node_id' => [$this->node->id]], ['range' => ['month']],
            ['range' => 'month', 'month' => ['2026-10']], ['range' => 'custom', 'start' => ['2026-10-01'], 'end' => '2026-10-18'],
            ['range' => 'custom', 'start' => "2026-10\0-01", 'end' => '2026-10-18']] as $filters) {
            $this->get(route('traffic.history', $filters))->assertRedirect(route('traffic.history'));
            $this->get(route('traffic.history'))->assertOk()->assertSee('请检查填写内容')->assertDontSee('区间总用量');
        }
    }

    #[DataProvider('restrictedActors')]
    public function test_existing_account_and_session_guards_protect_history(string $actor): void
    {
        if ($actor !== 'guest') {
            $viewer = User::factory()->admin()->create(['is_active' => $actor !== 'inactive', 'must_change_password' => $actor === 'first password']);
            $this->signIn($viewer);
            if ($actor === 'invalid session') {
                $this->withSession(['auth_version' => $viewer->auth_version - 1]);
            }
        }
        $response = $this->get(route('traffic.history'));
        $actor === 'first password'
            ? $response->assertOk()
            : $response->assertRedirect(route('login'));
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['inactive'], ['first password'], ['invalid session']];
    }

    public function test_history_matches_receipts_after_a_reset_retries_and_a_timezone_change(): void
    {
        TrafficDailyUsage::query()->delete();
        $plan = Plan::create(['name' => '历史测试模板', 'quota_gib' => null, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        MemberAssignment::forceCreate(['user_id' => $this->member->id, 'plan_id' => $plan->id,
            'assigned_at' => now(), 'upload_bytes' => 0, 'download_bytes' => 0]);
        DB::table('node_traffic_grants')->insert(['node_id' => $this->node->id, 'user_id' => $this->member->id, 'first_issued_at' => now()]);
        $report = ['batch_id' => str_repeat('a', 32), 'sampled_from' => 1, 'sampled_to' => 2,
            'entries' => [['user_id' => $this->member->id, 'upload_bytes' => 7, 'download_bytes' => 11]]];
        $accounting = app(TrafficAccounting::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-31T15:59:00Z'));
        $first = $accounting->receive($this->node, $report)->fresh();
        app(MemberAssignmentService::class)->resetUsage($this->admin, $this->member);
        $this->travelTo(CarbonImmutable::parse('2026-10-31T16:01:00Z'));
        $accounting->receive($this->node, [...$report, 'batch_id' => str_repeat('b', 32)]);
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'Pacific/Honolulu']);
        $accounting->receive($this->node, $report);
        $accounting->receive($this->node, [...$report, 'batch_id' => str_repeat('c', 32)]);
        $this->assertSame($first->getAttributes(), $first->fresh()->getAttributes());
        $this->member->assignment->forceFill(['revoked_at' => now()])->save();
        $this->signIn($this->admin)->get(route('traffic.history', ['range' => 'custom', 'start' => '2026-10-31', 'end' => '2026-11-01']))
            ->assertOk()->assertViewHas('totals', ['upload_bytes' => '21', 'download_bytes' => '33', 'total_bytes' => '54'])
            ->assertViewHas('tables', fn ($tables) => array_column($tables['daily']->items(), 'total_bytes') === ['18', '36']);
        $this->assertDatabaseCount('node_traffic_batches', 3);
        $this->assertSame(14, $this->member->assignment->fresh()->upload_bytes);
    }

    public function test_names_are_escaped_and_sensitive_fields_are_never_rendered(): void
    {
        $this->member->update(['name' => '<script>member()</script>']);
        $this->node->update(['name' => '<script>node()</script>']);
        $this->signIn($this->admin)->get(route('traffic.history'))->assertOk()
            ->assertSee('&lt;script&gt;member()&lt;/script&gt;', false)->assertSee('&lt;script&gt;node()&lt;/script&gt;', false)
            ->assertDontSee('<script>member()</script>', false)->assertDontSee('<script>node()</script>', false)
            ->assertDontSee($this->node->reality_private_key)->assertDontSee($this->node->reality_short_id);
    }

    public function test_traffic_table_has_mobile_row_headers_and_value_labels(): void
    {
        $response = $this->signIn($this->member)->get(route('traffic.history'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(2, $xpath->query('//table[contains(@class, "table-cards")]//th[@scope="row"]')->length);
        $this->assertSame(2, $xpath->query('//td[@data-label="上传"]')->length);
        $this->assertSame(2, $xpath->query('//td[@data-label="下载"]')->length);
        $this->assertSame(2, $xpath->query('//td[@data-label="合计"]')->length);
    }

    private function daily(User $member, Node $node, string $date, int $up, int $down): void
    {
        TrafficDailyUsage::create(['user_id' => $member->id, 'node_id' => $node->id, 'usage_date' => $date, 'upload_bytes' => $up, 'download_bytes' => $down]);
    }

    private function node(string $name, bool $active = true): Node
    {
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps();

        return $this->makeNode(['name' => $name, 'server_name' => 'www.apple.com',
            'sort_order' => 0, 'is_active' => $active], $vps);
    }

    private function snapshot(): array
    {
        return collect(['users', 'nodes', 'member_assignments', 'member_assignment_operations', 'traffic_daily_usages', 'node_traffic_batches'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }
}
