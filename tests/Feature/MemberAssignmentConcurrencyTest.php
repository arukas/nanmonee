<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AdminMcpToken;
use App\Models\MemberAssignment;
use App\Models\AccessGroup;
use App\Models\PlanOperation;
use App\Models\MemberAssignmentOperation;
use App\Models\Plan;
use App\Models\User;
use App\Models\Vps;
use App\Models\MemberCredential;
use App\Models\MemberCredentialOperation;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\NodeTrafficBatch;
use App\Models\TrafficDailyUsage;
use App\Services\MemberAssignmentService;
use App\Services\MemberCredentialService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class MemberAssignmentConcurrencyTest extends TestCase
{
    use AdminMcpClient;

    private string $database;

    private ?string $schema = null;

    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = tempnam(sys_get_temp_dir(), 'nanmonee-assignment-');
        if (DB::getDriverName() === 'pgsql') {
            $this->schema = 'concurrency_'.bin2hex(random_bytes(8));
            DB::statement('CREATE SCHEMA '.$this->schema);
            config(['database.connections.pgsql.search_path' => $this->schema]);
            DB::purge('pgsql');
        } else {
            config(['database.connections.sqlite.database' => $this->database]);
            DB::purge('sqlite');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }
        if ($this->schema) {
            DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
        }
        DB::disconnect();
        foreach (glob($this->database.'*') as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    public function test_simultaneous_initial_assignments_create_one_row_and_an_ordered_audit_chain(): void
    {
        [$actor, $member, $plan, $otherPlan] = $this->fixtures();
        $first = $this->worker($actor, $member, $plan, ['pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $otherPlan, ['attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($first->isRunning());
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);

        $assignment = MemberAssignment::sole();
        $this->assertSame($member->id, $assignment->user_id);
        $this->assertSame($otherPlan->id, $assignment->plan_id);
        $this->assertSame(20 * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $operations = MemberAssignmentOperation::orderBy('id')->get();
        $this->assertSame(['assigned', 'updated'], $operations->pluck('action')->all());
        $this->assertSame($operations[0]->values_after, $operations[1]->values_before);
        $this->assertSame(10 * MemberAssignment::BYTES_PER_GIB, $operations[1]->values_before['quota_bytes']);
        $this->assertSame(20 * MemberAssignment::BYTES_PER_GIB, $operations[1]->values_after['quota_bytes']);
        $this->assertSame($operations[0]->values_after['assigned_at'], $operations[1]->values_after['assigned_at']);
    }

    public function test_simultaneous_mcp_writes_share_one_call_and_operation(): void
    {
        [$actor, $member, $plan] = $this->fixtures();
        config(['admin-mcp.enabled' => true]);
        [$token] = $this->issueMcpToken($actor, [AdminMcpToken::MANAGE]);
        $first = $this->worker($actor, $member, $plan, [
            'mode' => 'mcp', 'pause' => $this->database.'.pause', 'release' => $this->database.'.release',
        ], $token);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $plan, ['mode' => 'mcp', 'attempt' => $this->database.'.attempt'], $token);
        $this->waitForMarker('.attempt');
        $this->assertTrue($first->isRunning() && $second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);

        $this->assertSame($first->getOutput(), $second->getOutput());
        $this->assertSame(1, DB::table('admin_mcp_calls')->where('tool', 'member_plan_assign')->count());
        $this->assertDatabaseCount('member_assignments', 1);
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    public function test_an_interleaved_usage_increment_is_not_lost_during_a_plan_switch(): void
    {
        [$actor, $member, $plan, $otherPlan] = $this->fixtures();
        app(MemberAssignmentService::class)->save($actor, $member, [
            'plan_id' => $plan->id, 'expires_at' => null, 'business_timezone' => 'Asia/Singapore',
        ]);
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $anchor = $assignment->assigned_at;
        $first = $this->worker($actor, $member, $otherPlan, ['pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $otherPlan, ['mode' => 'usage', 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);

        $assignment->refresh();
        $this->assertSame(20 * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertSame(118, $assignment->upload_bytes);
        $this->assertSame(231, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $this->assertDatabaseCount('member_assignments', 1);
        $this->assertDatabaseCount('member_assignment_operations', 2);
    }

    #[DataProvider('resetInterleavings')]
    public function test_a_reset_serializes_with_usage_plan_changes_and_another_reset(string $firstMode, string $secondMode): void
    {
        [$actor, $member, $plan, $otherPlan] = $this->fixtures();
        app(MemberAssignmentService::class)->save($actor, $member, [
            'plan_id' => $plan->id, 'expires_at' => null, 'business_timezone' => 'Asia/Singapore',
        ]);
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $anchor = $assignment->assigned_at;
        $first = $this->worker($actor, $member, $otherPlan, ['mode' => $firstMode, 'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $otherPlan, ['mode' => $secondMode, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($first->isRunning());
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);

        $assignment->refresh();
        $this->assertSame($secondMode === 'usage' ? 7 : 0, $assignment->upload_bytes);
        $this->assertSame($secondMode === 'usage' ? 9 : 0, $assignment->download_bytes);
        $this->assertSame((in_array('save', [$firstMode, $secondMode]) ? 20 : 10) * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $reset = MemberAssignmentOperation::where('action', 'usage_reset')->sole();
        $this->assertSame($firstMode === 'usage' ? 118 : 111, $reset->values_before['upload_bytes']);
        $this->assertSame($firstMode === 'usage' ? 231 : 222, $reset->values_before['download_bytes']);
        $this->assertSame([...$reset->values_before, 'upload_bytes' => 0, 'download_bytes' => 0], $reset->values_after);
        $this->assertSame($actor->id, $reset->actor_id);
        $this->assertDatabaseCount('member_assignments', 1);
        $this->assertDatabaseCount('member_assignment_operations', in_array('save', [$firstMode, $secondMode]) ? 3 : 2);
    }

    public static function resetInterleavings(): array
    {
        return [
            'increment after reset' => ['reset', 'usage'],
            'increment before reset' => ['usage', 'reset'],
            'quota update before reset' => ['save', 'reset'],
            'quota update after reset' => ['reset', 'save'],
            'two simultaneous resets' => ['reset', 'reset'],
        ];
    }

    #[DataProvider('automaticInterleavings')]
    public function test_automatic_resets_do_not_lose_usage_or_repeat_a_period(string $firstMode, string $secondMode): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-15T12:00:00Z'));
        [$actor, $member, $plan, $otherPlan] = $this->fixtures();
        app(MemberAssignmentService::class)->save($actor, $member, [
            'plan_id' => $plan->id, 'expires_at' => null, 'business_timezone' => 'Asia/Singapore',
        ]);
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $anchor = $assignment->assigned_at;
        $this->travelTo(CarbonImmutable::parse('2026-02-01T00:20:00Z'));
        $options = ['now' => now()->toIso8601String()];
        $first = $this->worker($actor, $member, $otherPlan, [...$options, 'mode' => $firstMode, 'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $otherPlan, [...$options, 'mode' => $secondMode, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($first->isRunning());
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);

        $assignment->refresh();
        $this->assertSame($secondMode === 'usage' ? 7 : 0, $assignment->upload_bytes);
        $this->assertSame($secondMode === 'usage' ? 9 : 0, $assignment->download_bytes);
        $this->assertSame('2026-02-01', $assignment->last_reset_period->toDateString());
        $this->assertSame('2026-02-28 16:00:00', $assignment->next_reset_at->toDateTimeString());
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $reset = MemberAssignmentOperation::whereIn('action', ['auto_reset', 'usage_reset'])->sole();
        $this->assertSame($firstMode === 'reset' ? 'usage_reset' : 'auto_reset', $reset->action);
        $this->assertSame($firstMode === 'reset' ? $actor->id : null, $reset->actor_id);
        $this->assertSame($firstMode === 'usage' ? 118 : 111, $reset->values_before['upload_bytes']);
        $this->assertSame($firstMode === 'usage' ? 231 : 222, $reset->values_before['download_bytes']);
        $this->assertSame((in_array('save', [$firstMode, $secondMode]) ? 20 : 10) * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertDatabaseCount('member_assignment_operations', in_array('save', [$firstMode, $secondMode]) ? 3 : 2);
    }

    public static function automaticInterleavings(): array
    {
        return [
            'increment after automatic reset' => ['auto', 'usage'],
            'increment before automatic reset' => ['usage', 'auto'],
            'quota before automatic reset' => ['save', 'auto'],
            'quota after automatic reset' => ['auto', 'save'],
            'two automatic resets' => ['auto', 'auto'],
            'manual before automatic reset' => ['reset', 'auto'],
            'manual after automatic reset' => ['auto', 'reset'],
        ];
    }

    private function fixtures(): array
    {
        return [
            User::factory()->admin()->create(),
            User::factory()->create(),
            Plan::create(['name' => '并发套餐', 'quota_gib' => 10, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]),
            Plan::create(['name' => '并发升级套餐', 'quota_gib' => 20, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]),
        ];
    }

    public function test_simultaneous_plan_switches_keep_usage_and_an_ordered_audit_chain(): void
    {
        [$actor, $member, $plan, $planTwo] = $this->fixtures();
        $planThree = Plan::create(['name' => '并发第三套餐', 'quota_gib' => 30, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);
        app(MemberAssignmentService::class)->save($actor, $member, [
            'plan_id' => $plan->id, 'business_timezone' => 'Asia/Singapore',
        ]);
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $anchor = $assignment->assigned_at;
        $first = $this->worker($actor, $member, $planTwo, ['pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $planThree, ['attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);
        $assignment->refresh();
        $this->assertSame($planThree->id, $assignment->plan_id);
        $this->assertSame(111, $assignment->upload_bytes);
        $this->assertSame(222, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $operations = MemberAssignmentOperation::orderBy('id')->get();
        $this->assertCount(3, $operations);
        $this->assertSame($plan->id, $operations[1]->values_before['plan_id']);
        $this->assertSame($planTwo->id, $operations[1]->values_after['plan_id']);
        $this->assertSame($operations[1]->values_after, $operations[2]->values_before);
        $this->assertSame($planThree->id, $operations[2]->values_after['plan_id']);
    }

    public function test_a_group_disabled_while_a_plan_binding_waits_cannot_be_newly_assigned(): void
    {
        [$actor, $member, $plan] = $this->fixtures();
        $group = AccessGroup::create(['name' => '即将停用', 'is_active' => true]);
        $first = $this->worker($actor, $member, $plan, ['mode' => 'disable_group', 'group_id' => $group->id, 'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $plan, ['mode' => 'plan', 'access_group_ids' => [$group->id], 'expect_validation' => true, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);
        $this->assertStringContainsString('access_group_ids', $second->getOutput());
        $this->assertFalse($group->fresh()->is_active);
        $this->assertSame([], $plan->accessGroups()->pluck('access_groups.id')->all());
        $this->assertDatabaseCount('plan_operations', 0);
    }

    #[DataProvider('templateGroupInterleavings')]
    public function test_plan_group_edits_and_assignments_serialize_and_live_reflect_final_groups(string $firstMode, string $secondMode): void
    {
        [$actor, $member, $plan] = $this->fixtures();
        $old = AccessGroup::create(['name' => '原默认组', 'is_active' => true]);
        $new = AccessGroup::create(['name' => '新默认组', 'is_active' => true]);
        $plan->accessGroups()->sync([$old->id]);
        $firstOptions = $firstMode === 'plan' ? ['access_group_ids' => [$new->id]] : [];
        $secondOptions = $secondMode === 'plan' ? ['access_group_ids' => [$new->id]] : [];
        $first = $this->worker($actor, $member, $plan, [...$firstOptions, 'mode' => $firstMode, 'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $plan, [...$secondOptions, 'mode' => $secondMode, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);
        $this->assertSame([$new->id], $plan->accessGroups->modelKeys());
        $this->assertSame([$new->id], MemberAssignment::sole()->plan->accessGroups->modelKeys());
        $this->assertDatabaseCount('member_assignment_operations', 1);
        $this->assertDatabaseCount('plan_operations', 1);
        $this->assertSame([$old->id], PlanOperation::sole()->values_before['access_group_ids']);
        $this->assertSame([$new->id], PlanOperation::sole()->values_after['access_group_ids']);
    }

    public static function templateGroupInterleavings(): array
    {
        return [['plan', 'save'], ['save', 'plan']];
    }

    #[DataProvider('credentialInterleavings')]
    public function test_credential_creation_and_reset_serialize_without_replays(string $mode): void
    {
        [$actor, $member, $plan] = $this->fixtures();
        $rotating = $mode === 'rotate';
        if ($rotating) {
            app(MemberCredentialService::class)->create($actor, $member);
        }
        $first = $this->worker($actor, $member, $plan, ['mode' => 'credential_'.$mode, 'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $plan, ['mode' => 'credential_'.$mode, 'expect_validation' => $rotating, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);

        $credential = MemberCredential::sole();
        $this->assertSame($rotating ? 2 : 1, $credential->connection_version);
        $this->assertSame($rotating ? 2 : 1, $credential->subscription_version);
        $this->assertSame(hash('sha256', $credential->subscription_token), $credential->subscription_token_hash);
        $operations = MemberCredentialOperation::orderBy('id')->get();
        $this->assertSame($rotating ? ['created', 'credentials_reset'] : ['created'], $operations->pluck('action')->all());
        if ($rotating) {
            $this->assertSame($operations[0]->values_after, $operations[1]->values_before);
            $this->assertStringContainsString('version', $second->getOutput());
        }
        $this->assertDatabaseCount('member_assignments', 0);
    }

    public static function credentialInterleavings(): array
    {
        return [['create'], ['rotate']];
    }

    public function test_concurrent_node_key_rotation_only_changes_the_key_once(): void
    {
        [$actor, $member, $plan] = $this->fixtures();
        $version = 1;
        $node = $this->makeNode(['name' => '并发节点', 'port' => 31443, 'is_active' => false], $this->makeVps());
        $options = ['mode' => 'node_api_key', 'node_id' => $node->id, 'version' => $version];
        $first = $this->worker($actor, $member, $plan, [...$options, 'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $plan, [...$options, 'expect_validation' => true, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);
        $node->refresh();
        $this->assertSame($version + 1, $node->api_key_version);
        $this->assertSame(hash('sha256', $node->api_key), $node->api_key_hash);
        $this->assertSame($version ? 'api_key_rotated' : 'api_key_created', NodeOperation::sole()->action);
        $this->assertStringContainsString('version', $second->getOutput());
        $this->assertSame($node->getRawOriginal('reality_private_key'), $node->getRawOriginal('reality_private_key'));
        $this->assertFalse($node->is_active);
    }

    private function worker(User $actor, User $member, Plan $plan, array $options, ?string $mcpBearer = null): Process
    {
        $arguments = [
            'database' => $this->database, 'actor_id' => $actor->id, 'member_id' => $member->id,
            'driver' => DB::getDriverName(), 'schema' => $this->schema,
            'plan_id' => $plan->id, 'mode' => 'save', ...$options,
        ];
        $process = new Process([PHP_BINARY, base_path('tests/Support/member-assignment-worker.php'), json_encode($arguments, JSON_THROW_ON_ERROR)], base_path(), [
            'APP_ENV' => 'testing',
            ...($mcpBearer === null ? [] : ['NANMONEE_MCP_TEST_BEARER' => $mcpBearer]),
        ]);
        $process->setTimeout(10);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    #[DataProvider('trafficInterleavings')]
    public function test_real_traffic_batches_serialize_with_receipts_resets_and_plan_changes(string $firstMode, string $secondMode, bool $otherNode): void
    {
        [$actor, $member, $plan, $otherPlan] = $this->fixtures();
        MemberAssignment::forceCreate(['user_id' => $member->id, 'plan_id' => $plan->id,
            'assigned_at' => '2026-01-01 00:00:00', 'next_reset_at' => '2026-01-31 16:00:00', 'upload_bytes' => 111, 'download_bytes' => 222]);
        $node = $this->trafficNode();
        $another = $otherNode ? $this->trafficNode() : $node;
        foreach (array_unique([$node->id, $another->id]) as $nodeId) {
            DB::table('node_traffic_grants')->insert(['node_id' => $nodeId, 'user_id' => $member->id, 'first_issued_at' => now()]);
        }
        $options = ['now' => '2026-02-01T01:00:00Z', 'batch_id' => str_repeat('a', 32)];
        $first = $this->worker($actor, $member, $otherPlan, [...$options, 'mode' => $firstMode, 'node_id' => $node->id,
            'pause' => $this->database.'.pause', 'release' => $this->database.'.release']);
        $this->waitForMarker('.pause');
        $second = $this->worker($actor, $member, $otherPlan, [...$options, 'mode' => $secondMode, 'node_id' => $another->id, 'attempt' => $this->database.'.attempt']);
        $this->waitForMarker('.attempt');
        $this->assertTrue($first->isRunning());
        $this->assertTrue($second->isRunning());
        file_put_contents($this->database.'.release', 'go');
        $this->finish($first);
        $this->finish($second);
        $resetFirst = in_array($firstMode, ['reset', 'auto']);
        $resetLast = in_array($secondMode, ['reset', 'auto']);
        $assignment = MemberAssignment::sole();
        $this->assertSame($resetLast ? 0 : ($resetFirst ? 7 : ($otherNode ? 125 : 118)), $assignment->upload_bytes);
        $this->assertSame($resetLast ? 0 : ($resetFirst ? 9 : ($otherNode ? 240 : 231)), $assignment->download_bytes);
        $this->assertSame((in_array('save', [$firstMode, $secondMode]) ? 20 : 10) * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertDatabaseCount('node_traffic_batches', $otherNode ? 2 : 1);
        $this->assertSame($otherNode ? 14 : 7, (int) TrafficDailyUsage::sum('upload_bytes'));
        $this->assertSame($otherNode ? 18 : 9, (int) TrafficDailyUsage::sum('download_bytes'));
        if ($resetFirst || $resetLast) {
            $operation = MemberAssignmentOperation::whereIn('action', ['usage_reset', 'auto_reset'])->sole();
            $this->assertSame($resetFirst ? 111 : 118, $operation->values_before['upload_bytes']);
            $this->assertSame($resetFirst ? 222 : 231, $operation->values_before['download_bytes']);
            $this->assertSame($resetFirst ? $operation->id : null, NodeTrafficBatch::sole()->entries[0]['reset_operation_id']);
        }
    }

    public static function trafficInterleavings(): array
    {
        return [['traffic', 'traffic', false], ['traffic', 'traffic', true], ['traffic', 'reset', false], ['reset', 'traffic', false],
            ['traffic', 'auto', false], ['auto', 'traffic', false], ['traffic', 'save', false], ['save', 'traffic', false]];
    }

    private function trafficNode(): Node
    {
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps();

        return $this->makeNode(['name' => '并发上报节点', 'sort_order' => 0, 'is_active' => true], $vps);
    }

    private function waitForMarker(string $suffix): void
    {
        $deadline = microtime(true) + 5;
        while (! is_file($this->database.$suffix)) {
            if (microtime(true) > $deadline) {
                $outputs = array_map(fn (Process $process) => $process->getOutput().$process->getErrorOutput(), $this->processes);
                $this->fail('Worker did not reach '.$suffix.': '.implode("\n", $outputs));
            }
            usleep(10000);
        }
    }

    private function finish(Process $process): void
    {
        $this->assertSame(0, $process->wait(), $process->getOutput().$process->getErrorOutput());
    }
}
