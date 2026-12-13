<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\MemberAssignmentOperation;
use App\Models\Node;
use App\Models\NodeTrafficBatch;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\TrafficDailyUsage;
use App\Models\User;
use App\Models\Vps;
use App\Services\MemberAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseGuards;
use Tests\TestCase;

class NodeTrafficTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Node $node;
    private array $members;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-17T16:30:00Z'));
        $this->admin = User::factory()->admin()->create(['id' => 1]);
        $plan = Plan::create(['name' => '流量套餐', 'quota_gib' => null, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $this->members = [User::factory()->create(['id' => 2]), User::factory()->create(['id' => 3])];
        foreach ($this->members as $member) {
            MemberAssignment::forceCreate(['user_id' => $member->id, 'plan_id' => $plan->id,
                'assigned_at' => now(), 'upload_bytes' => 0, 'download_bytes' => 0]);
        }
        $this->node = $this->node();
    }

    public function test_real_report_contract_commits_independent_usage_and_daily_node_member_totals(): void
    {
        $report = $this->fixture('traffic-report');
        $ack = $this->fixture('traffic-ack');
        $response = $this->report($report)->assertOk()->assertExactJson($ack)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->assertUsage(7, 11, 13, 17);
        $this->assertDatabaseCount('node_traffic_batches', 1);
        $this->assertDatabaseCount('traffic_daily_usages', 2);
        $batch = NodeTrafficBatch::sole();
        $this->assertSame('2026-10-18', $batch->usage_date);
        $this->assertSame('Asia/Singapore', $batch->business_timezone);
        $this->assertSame('1.00', $batch->traffic_multiplier);
        $this->assertSame([2, 3], array_column($batch->entries, 'user_id'));
        $this->assertSame([null, null], array_column($batch->entries, 'reset_operation_id'));
        $this->assertSame(20, (int) TrafficDailyUsage::sum('upload_bytes'));
        $this->assertSame(28, (int) TrafficDailyUsage::sum('download_bytes'));
        $this->assertStringNotContainsString($this->node->api_key, $batch->toJson().$response->getContent());
        $this->assertDatabaseCount('member_assignment_operations', 0);
        $this->assertTrue($this->node->fresh()->last_seen_at->equalTo(now()));
    }

    public function test_new_batches_use_the_nodes_current_multiplier_and_keep_raw_receipts_on_replay(): void
    {
        $report = $this->fixture('traffic-report');
        $this->node->update(['traffic_multiplier' => '0.50']);
        $this->report($report)->assertOk();
        $this->assertUsage(4, 6, 7, 9);
        $first = NodeTrafficBatch::sole();
        $this->assertSame('0.50', $first->traffic_multiplier);
        $this->assertSame([7, 13], array_column($first->entries, 'upload_bytes'));
        $this->assertSame([11, 17], array_column($first->entries, 'download_bytes'));

        $this->node->update(['traffic_multiplier' => '2.00']);
        $this->report($report)->assertOk()->assertExactJson($this->fixture('traffic-ack'));
        $this->assertUsage(4, 6, 7, 9);
        $this->assertSame($first->getRawOriginal(), NodeTrafficBatch::sole()->getRawOriginal());
        $this->report([...$report, 'batch_id' => str_repeat('b', 32)])->assertOk();
        $this->assertUsage(18, 28, 33, 43);

        $other = $this->node();
        $other->update(['traffic_multiplier' => '0.00']);
        $this->report($report, $other)->assertOk();
        $this->assertUsage(18, 28, 33, 43);
        $this->assertSame(['0.50', '2.00', '0.00'], NodeTrafficBatch::orderBy('id')->pluck('traffic_multiplier')->all());
        $this->assertSame(51, (int) TrafficDailyUsage::sum('upload_bytes'));
        $this->assertSame(71, (int) TrafficDailyUsage::sum('download_bytes'));
    }

    public function test_confirmation_loss_and_reordered_retries_keep_the_first_receipt_and_never_charge_twice(): void
    {
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $before = NodeTrafficBatch::sole()->getRawOriginal();
        $report['traffic'] = array_reverse($report['traffic'], true);
        $this->travel(2)->days();
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'Pacific/Honolulu']);
        $this->report($report)->assertOk()->assertExactJson($this->fixture('traffic-ack'));
        $this->assertTrue($this->node->fresh()->last_seen_at->equalTo(now()));
        $this->assertSame($before, NodeTrafficBatch::sole()->getRawOriginal());
        $this->assertUsage(7, 11, 13, 17);
        $this->assertDatabaseCount('traffic_daily_usages', 2);
    }

    public function test_same_id_changed_content_is_rejected_but_equal_amounts_in_new_batches_are_charged(): void
    {
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $changed = $report;
        $changed['traffic'][2] = [8, 10];
        $this->report($changed)->assertStatus(409);
        $this->report([...$report, 'sampled_to' => $report['sampled_to'] + 1])->assertStatus(409);
        $this->report([...$report, 'batch_id' => str_repeat('b', 32)])->assertOk();
        $this->assertUsage(14, 22, 26, 34);
        $this->assertDatabaseCount('node_traffic_batches', 2);
    }

    public function test_two_nodes_have_separate_receipts_and_aggregate_into_the_same_personal_usage(): void
    {
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $other = $this->node();
        $this->report($report, $other)->assertOk();
        $this->assertUsage(14, 22, 26, 34);
        $this->assertDatabaseCount('node_traffic_batches', 2);
        $this->assertDatabaseCount('traffic_daily_usages', 4);
        $this->assertSame(14, (int) TrafficDailyUsage::where('user_id', 2)->sum('upload_bytes'));
        $this->assertSame(28, (int) TrafficDailyUsage::where('node_id', $other->id)->sum('download_bytes'));
    }

    public function test_late_new_batches_use_the_receiving_day_and_actual_reset_while_old_receipts_survive_reset(): void
    {
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $first = NodeTrafficBatch::sole()->getRawOriginal();
        app(MemberAssignmentService::class)->resetUsage($this->admin, $this->members[0]);
        $operation = MemberAssignmentOperation::sole();
        $this->assertSame(7, $operation->values_before['upload_bytes']);
        $this->assertSame(11, $operation->values_before['download_bytes']);
        $this->travel(1)->days();
        $this->report($report)->assertOk();
        $this->assertUsage(0, 0, 13, 17);
        $this->assertSame($first, NodeTrafficBatch::sole()->getRawOriginal());
        $this->report([...$report, 'batch_id' => str_repeat('c', 32)])->assertOk();
        $batch = NodeTrafficBatch::latest('id')->first();
        $this->assertSame('2026-10-19', $batch->usage_date);
        $this->assertSame($operation->id, $batch->entries[0]['reset_operation_id']);
        $this->assertNull($batch->entries[1]['reset_operation_id']);
        $this->assertUsage(7, 11, 26, 34);
        $this->assertSame(14, (int) TrafficDailyUsage::where('user_id', 2)->sum('upload_bytes'));
        $this->assertDatabaseCount('traffic_daily_usages', 4);
    }

    public function test_automatic_reset_preserves_history_and_deduplication_and_records_the_new_period(): void
    {
        $member = $this->members[0];
        $member->assignment->plan->update(['reset_mode' => ResetMode::MonthlyFirstDay]);
        $member->assignment->forceFill(['assigned_at' => '2026-09-01 00:00:00', 'next_reset_at' => '2026-10-31 16:00:00'])->save();
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-10-31T16:30:00Z'));
        $this->assertTrue(app(MemberAssignmentService::class)->resetAutomatically($member));
        $this->report($report)->assertOk();
        $this->assertUsage(0, 0, 13, 17);
        $this->report([...$report, 'batch_id' => str_repeat('d', 32)])->assertOk();
        $operation = MemberAssignmentOperation::sole();
        $this->assertSame('auto_reset', $operation->action);
        $this->assertSame($operation->id, NodeTrafficBatch::latest('id')->first()->entries[0]['reset_operation_id']);
        $this->assertUsage(7, 11, 26, 34);
        $this->assertSame(14, (int) TrafficDailyUsage::where('user_id', 2)->sum('upload_bytes'));
    }

    public function test_already_measured_bytes_remain_billable_after_authorization_changes(): void
    {
        $this->members[0]->update(['is_active' => false]);
        $this->members[0]->assignment->plan->update(['quota_gib' => 0]);
        $this->members[0]->assignment->forceFill(['expires_at' => now()->subDay(), 'revoked_at' => now()])->save();
        $this->report($this->fixture('traffic-report'))->assertOk();
        $this->assertUsage(7, 11, 13, 17);
    }

    #[DataProvider('invalidReports')]
    public function test_invalid_report_values_are_rejected_without_any_partial_accounting(array $changes): void
    {
        $this->report([...$this->fixture('traffic-report'), ...$changes])->assertStatus(422)->assertExactJson(['message' => 'Unprocessable Content']);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 0);
    }

    public static function invalidReports(): array
    {
        return [
            'legacy protocol' => [['protocol' => null]], 'unknown protocol' => [['protocol' => 'other']],
            'short ID' => [['batch_id' => 'abc']], 'uppercase ID' => [['batch_id' => str_repeat('A', 32)]],
            'array ID' => [['batch_id' => []]], 'negative time' => [['sampled_from' => -1]],
            'string time' => [['sampled_from' => '1']], 'float time' => [['sampled_to' => 10.5]],
            'boolean time' => [['sampled_to' => true]], 'huge time' => [['sampled_to' => PHP_INT_MAX]],
            'reversed window' => [['sampled_to' => 0]], 'null traffic' => [['traffic' => null]],
            'empty traffic' => [['traffic' => []]], 'list traffic' => [['traffic' => [[1, 2]]]],
            'leading zero member' => [['traffic' => ['02' => [1, 2]]]],
            'overflow member ID' => [['traffic' => ['9223372036854775808' => [1, 2]]]],
            'unknown member' => [['traffic' => [99999 => [1, 2]]]], 'admin member' => [['traffic' => [1 => [1, 2]]]],
            'negative bytes' => [['traffic' => [2 => [-1, 2]]]], 'float bytes' => [['traffic' => [2 => [1.5, 2]]]],
            'boolean bytes' => [['traffic' => [2 => [true, 2]]]], 'string bytes' => [['traffic' => [2 => ['1', 2]]]],
            'overflow bytes' => [['traffic' => [2 => ['9223372036854775808', 2]]]],
            'short pair' => [['traffic' => [2 => [1]]]], 'long pair' => [['traffic' => [2 => [1, 2, 3]]]],
            'object pair' => [['traffic' => [2 => (object) ['0' => 1, '1' => 2]]]],
            'zero only' => [['traffic' => [2 => [0, 0]]]],
            'too many members' => [['traffic' => array_fill(1, 1001, [1, 2])]],
        ];
    }

    public function test_unassigned_members_are_rejected_without_skipping_or_partially_accepting_a_batch(): void
    {
        $member = User::factory()->create(['id' => 4]);
        $report = $this->fixture('traffic-report');
        $report['traffic'][$member->id] = [1, 2];
        $this->report($report)->assertStatus(422);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
    }

    public function test_a_node_cannot_charge_a_member_it_has_never_been_sent(): void
    {
        DB::table('node_traffic_grants')->where('node_id', $this->node->id)->where('user_id', $this->members[1]->id)->delete();
        $this->report($this->fixture('traffic-report'))->assertStatus(422);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 0);
    }

    public function test_counter_overflow_rolls_back_all_members_and_daily_totals(): void
    {
        $this->members[1]->assignment->forceFill(['download_bytes' => PHP_INT_MAX])->save();
        $this->report($this->fixture('traffic-report'))->assertStatus(422);
        $this->assertUsage(0, 0, 0, PHP_INT_MAX);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 0);
    }

    public function test_daily_overflow_rolls_back_personal_counters_and_receipt(): void
    {
        TrafficDailyUsage::create(['node_id' => $this->node->id, 'user_id' => 3, 'usage_date' => '2026-10-18', 'upload_bytes' => PHP_INT_MAX, 'download_bytes' => 0]);
        $this->report($this->fixture('traffic-report'))->assertStatus(422);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 1);
        $this->assertSame(PHP_INT_MAX, TrafficDailyUsage::sole()->upload_bytes);
    }

    public function test_signed_64_bit_byte_limit_is_accepted_without_float_conversion(): void
    {
        $this->report([...$this->fixture('traffic-report'), 'traffic' => [2 => [PHP_INT_MAX, 0]]])->assertOk();
        $this->assertUsage(PHP_INT_MAX, 0, 0, 0);
        $this->assertSame(PHP_INT_MAX, TrafficDailyUsage::sole()->upload_bytes);
        $this->assertSame(PHP_INT_MAX, NodeTrafficBatch::sole()->entries[0]['upload_bytes']);
    }

    public function test_multiplier_overflow_rolls_back_prior_members_and_receipts(): void
    {
        $this->node->update(['traffic_multiplier' => '2.00']);
        $this->report([...$this->fixture('traffic-report'), 'traffic' => [
            $this->members[0]->id => [7, 11],
            $this->members[1]->id => [PHP_INT_MAX, 0],
        ]])->assertStatus(422);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 0);
    }

    public function test_oversized_requests_are_rejected_before_accounting(): void
    {
        $this->report([...$this->fixture('traffic-report'), 'padding' => str_repeat('x', 262144)])->assertStatus(413);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 0);
    }

    public function test_database_failure_never_acknowledges_or_partially_charges_a_batch(): void
    {
        DatabaseGuards::failInsertsInto('node_traffic_batches');
        config(['app.debug' => true]);
        $this->report($this->fixture('traffic-report'))->assertStatus(500)->assertExactJson(['message' => 'Internal Server Error']);
        $this->assertUsage(0, 0, 0, 0);
        $this->assertDatabaseCount('node_traffic_batches', 0);
        $this->assertDatabaseCount('traffic_daily_usages', 0);
    }

    public function test_authentication_applies_to_reports_and_retries_before_deduplication(): void
    {
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $other = $this->node();
        $this->postJson('https://localhost/api/node/v1/report', $report, [...$this->headers($this->node), 'X-Nanmonee-Node-Id' => (string) $other->id])->assertUnauthorized();
        $this->signIn($this->admin)->postJson('https://localhost/api/node/v1/report', $report)->assertUnauthorized();
        $this->node->update(['is_active' => false]);
        $this->report($report)->assertForbidden();
        $this->node->update(['is_active' => true]);
        $old = $this->headers($this->node);
        $token = bin2hex(random_bytes(32));
        $this->node->forceFill(['api_key' => $token, 'api_key_hash' => hash('sha256', $token), 'api_key_version' => 2])->save();
        $this->postJson('https://localhost/api/node/v1/report', $report, $old)->assertUnauthorized();
        $this->report($report)->assertOk();
        $this->assertUsage(7, 11, 13, 17);
    }

    public function test_legacy_handshake_is_rejected_and_the_fixed_protocol_is_negotiated_explicitly(): void
    {
        $this->postJson('https://localhost/api/node/v1/handshake', [])->assertUnauthorized();
        $this->postJson('https://localhost/api/node/v1/handshake', [], $this->headers($this->node))->assertStatus(409);
        $this->postJson('https://localhost/api/node/v1/handshake', ['report_protocol' => 'other'], $this->headers($this->node))->assertStatus(409);
        $this->postJson('https://localhost/api/node/v1/handshake', ['report_protocol' => 'nanmonee-traffic-v1', 'access_protocol' => 'nanmonee-access-v1', 'node_backend_protocol' => 'nanmonee-node-v1', 'node_backend_version' => '0.9.0'], $this->headers($this->node))
            ->assertOk()->assertExactJson($this->fixture('handshake-response'));
    }

    public function test_weekly_window_uses_billable_bytes_once_and_waits_for_the_next_positive_report(): void
    {
        $plan = Plan::sole();
        $plan->update(['reset_mode' => ResetMode::WeeklyMonday, 'quota_gib' => 5, 'five_hour_quota_gib' => 1]);
        $pro = Plan::create(['name' => '仅周量', 'reset_mode' => ResetMode::WeeklyMonday, 'quota_gib' => 10, 'is_active' => true]);
        $this->members[1]->assignment->update(['plan_id' => $pro->id]);
        $report = $this->fixture('traffic-report');
        $this->node->update(['traffic_multiplier' => '0.00']);
        $this->report($report)->assertOk();
        $assignment = $this->members[0]->fresh()->assignment;
        $this->assertNull($assignment->five_hour_started_at);
        $this->node->update(['traffic_multiplier' => '0.50']);
        $first = [...$report, 'batch_id' => str_repeat('b', 32)];
        $this->report($first)->assertOk();
        $start = CarbonImmutable::now();
        $this->travel(2)->hours();
        $this->report($first)->assertOk();
        $this->assertSame(10, $assignment->refresh()->five_hour_used_bytes);
        $this->report([...$report, 'batch_id' => str_repeat('c', 32)])->assertOk();
        $this->assertTrue($assignment->refresh()->five_hour_started_at->eq($start));
        $this->assertSame(20, $assignment->fiveHourUsedBytes(CarbonImmutable::now()));
        $this->travel(3)->hours();
        $this->assertNull($assignment->fiveHourResetsAt(CarbonImmutable::now()));
        $this->assertSame(0, $assignment->fiveHourUsedBytes(CarbonImmutable::now()));
        $this->travel(90)->minutes();
        $this->report([...$report, 'batch_id' => str_repeat('d', 32)])->assertOk();
        $this->assertTrue($assignment->refresh()->five_hour_started_at->eq(now()));
        $this->assertSame(10, $assignment->five_hour_used_bytes);
        $this->assertUsage(12, 18, 21, 27);
        $this->assertNull($this->members[1]->fresh()->assignment->five_hour_started_at);
        $this->assertSame(0, $this->members[1]->fresh()->assignment->five_hour_used_bytes);
    }

    public function test_first_monday_report_settles_the_week_before_billing_and_preserves_the_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T15:59:59Z'));
        $plan = Plan::sole();
        $plan->update(['reset_mode' => ResetMode::WeeklyMonday, 'quota_gib' => 5, 'five_hour_quota_gib' => 1]);
        $assignment = $this->members[0]->assignment;
        $assignment->forceFill(['next_reset_at' => now()->addSecond()])->save();
        $report = $this->fixture('traffic-report');
        $this->report($report)->assertOk();
        $this->travel(1)->seconds();
        $second = [...$report, 'batch_id' => str_repeat('b', 32)];
        $this->report($second)->assertOk();
        $this->report($second)->assertOk();
        $this->assertSame(7, $assignment->refresh()->upload_bytes);
        $this->assertSame(11, $assignment->download_bytes);
        $this->assertSame(36, $assignment->five_hour_used_bytes);
        $this->assertSame('2026-12-20 16:00:00', $assignment->next_reset_at->toDateTimeString());
        $reset = MemberAssignmentOperation::sole();
        $this->assertSame('auto_reset', $reset->action);
        $this->assertSame($reset->id, NodeTrafficBatch::where('batch_id', $second['batch_id'])->sole()->entries[0]['reset_operation_id']);
        $service = app(MemberAssignmentService::class);
        $this->assertFalse($service->resetAutomatically($this->members[0]));
        $this->assertNotNull($service->resetUsage($this->admin, $this->members[0]));
        $this->assertNull($assignment->refresh()->five_hour_started_at);
        $this->assertSame(0, $assignment->five_hour_used_bytes);
    }

    public function test_switching_weekly_plans_settles_the_week_and_only_carries_the_window_when_requested(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T16:00:00Z'));
        $member = $this->members[0];
        $policy = ['reset_mode' => ResetMode::WeeklyMonday, 'quota_gib' => 5, 'five_hour_quota_gib' => 1, 'is_active' => true];
        $first = Plan::sole();
        $first->update($policy);
        $second = Plan::create([...$policy, 'name' => '新周套餐']);
        $assignment = $member->assignment;
        $assignment->forceFill(['next_reset_at' => now(), 'upload_bytes' => 42, 'five_hour_started_at' => now()->subHour(), 'five_hour_used_bytes' => 42])->save();
        $service = app(MemberAssignmentService::class);
        $service->save($this->admin, $member, ['plan_id' => $second->id, 'business_timezone' => 'Asia/Singapore', 'usage_handling' => 'keep']);
        $this->assertSame(0, $assignment->refresh()->upload_bytes);
        $this->assertSame(42, $assignment->five_hour_used_bytes);
        $this->assertTrue($assignment->five_hour_started_at->eq(now()->subHour()));
        $service->save($this->admin, $member, ['plan_id' => $first->id, 'business_timezone' => 'Asia/Singapore', 'usage_handling' => 'reset']);
        $this->assertSame(0, $assignment->refresh()->five_hour_used_bytes);
        $this->assertNull($assignment->five_hour_started_at);
    }

    private function assertUsage(int $upA, int $downA, int $upB, int $downB): void
    {
        $this->assertSame([$upA, $downA, $upB, $downB], [
            $this->members[0]->fresh()->assignment->upload_bytes, $this->members[0]->fresh()->assignment->download_bytes,
            $this->members[1]->fresh()->assignment->upload_bytes, $this->members[1]->fresh()->assignment->download_bytes,
        ]);
    }

    private function report(array $report, ?Node $node = null)
    {
        $node ??= $this->node;

        return $this->postJson('https://localhost/api/node/v1/report', $report, $this->headers($node));
    }

    private function headers(Node $node): array
    {
        return ['Authorization' => 'Bearer '.$node->api_key, 'X-Nanmonee-Node-Id' => (string) $node->id];
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/xboard-node-v1.13/'.$name.'.json')), true);
    }

    private function node(): Node
    {
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps();
        $node = $this->makeNode(['name' => '上报节点', 'server_name' => 'www.apple.com',
            'handshake_address' => 'www.apple.com', 'handshake_port' => 443, 'sort_order' => 0, 'is_active' => true], $vps);
        foreach ($this->members as $member) {
            DB::table('node_traffic_grants')->insert(['node_id' => $node->id, 'user_id' => $member->id, 'first_issued_at' => now()]);
        }

        return $node;
    }
}
