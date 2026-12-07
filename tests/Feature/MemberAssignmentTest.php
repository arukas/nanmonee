<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AccessGroup;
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
use App\Services\MemberCredentialService;
use App\Services\NodeAccess;
use App\Services\TrafficAccounting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MemberAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_directly_binds_plans_to_members_without_personal_overrides(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $planA = $this->plan(['name' => '基础套餐', 'quota_gib' => 100]);
        $planB = $this->plan(['name' => '大流量套餐', 'quota_gib' => 150]);
        $this->signIn($admin);

        $this->get(route('members.edit', $first))->assertOk()->assertSee(route('members.assignment.edit', $first));
        $this->get($this->url($first))->assertOk()
            ->assertSee('尚未绑定套餐')
            ->assertSee('基础套餐')
            ->assertDontSee('name="quota_gib"', false)
            ->assertDontSee('name="quota_unlimited"', false)
            ->assertDontSee('name="reset_mode"', false)
            ->assertDontSee('name="access_group_ids[]"', false);
        $this->assertDatabaseCount('member_assignments', 0);

        $this->put($this->url($first), $this->input($planA))->assertRedirect($this->url($first));
        $this->put($this->url($second), [...$this->input($planB), 'expires_at' => '2027-01-31T23:59'])
            ->assertRedirect($this->url($second));

        $one = $first->assignment;
        $two = $second->assignment;
        $this->assertSame(100 * MemberAssignment::BYTES_PER_GIB, $one->quotaBytes());
        $this->assertSame(150 * MemberAssignment::BYTES_PER_GIB, $two->quotaBytes());
        $this->assertNull($one->expires_at);
        $this->assertSame('2027-01-31 15:59:00', $two->expires_at->toDateTimeString());
        $this->assertSame(ResetMode::MonthlyFirstDay, $one->resetMode());
        $this->assertSame(0, $one->upload_bytes);
        $this->assertSame(0, $one->download_bytes);
        $this->assertTrue($one->member->is($first));
        $this->assertTrue($one->plan->is($planA));
        $this->get($this->url($first))->assertOk()->assertSee('100 GiB')->assertSee('长期有效');
        $this->get($this->url($second))->assertOk()->assertSee('value="2027-01-31T23:59"', false)->assertSee('150 GiB');

        $operations = MemberAssignmentOperation::orderBy('id')->get();
        $this->assertCount(2, $operations);
        $this->assertSame(['assigned', 'assigned'], $operations->pluck('action')->all());
        $this->assertNull($operations[0]->values_before);
        $this->assertSame($one->quotaBytes(), $operations[0]->values_after['quota_bytes']);
        $this->assertSame('基础套餐', $operations[0]->values_after['plan_name']);
        $this->assertSame(0, $operations[0]->values_after['upload_bytes']);
        $this->assertTrue($operations[0]->actor->is($admin));
        $this->assertTrue($operations[0]->assignment->is($one));
        $this->assertTrue($operations[0]->created_at->equalTo(now()));
    }

    public function test_extending_replacing_revoking_and_reassigning_preserves_usage_and_anchor(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan();
        $other = $this->plan(['name' => '另一套餐', 'quota_gib' => null, 'reset_mode' => ResetMode::Never]);
        $zeroPlan = $this->plan(['name' => '零额度套餐', 'quota_gib' => 0, 'reset_mode' => ResetMode::Never]);
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 3_000_000_000, 'download_bytes' => 5_000_000_000])->save();
        $anchor = $assignment->assigned_at;
        $this->travel(2)->days();

        $this->put($this->url($member), [...$this->input($plan), 'expires_at' => '2027-03-01T12:00'])->assertRedirect();
        $this->put($this->url($member), [...$this->input($other), 'expires_at' => '2028-03-01T12:00'])->assertRedirect();
        $this->assertSame($other->id, $assignment->fresh()->plan_id);
        $this->assertSame('另一套餐', $assignment->fresh()->planName());
        $this->assertNull($assignment->fresh()->quotaBytes());

        $this->delete($this->url($member))->assertRedirect();
        $this->assertNotNull($assignment->fresh()->revoked_at);
        $this->get($this->url($member))->assertOk()->assertSee('已撤销');
        $this->put($this->url($member), $this->input($zeroPlan))->assertRedirect();

        $assignment->refresh();
        $this->assertDatabaseCount('member_assignments', 1);
        $this->assertNull($assignment->revoked_at);
        $this->assertSame(0, $assignment->quotaBytes());
        $this->assertSame(3_000_000_000, $assignment->upload_bytes);
        $this->assertSame(5_000_000_000, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $operations = MemberAssignmentOperation::orderBy('id')->get();
        $this->assertSame(['assigned', 'updated', 'updated', 'revoked', 'reassigned'], $operations->pluck('action')->all());

        foreach ($operations->skip(1) as $operation) {
            $this->assertSame(3_000_000_000, $operation->values_before['upload_bytes']);
            $this->assertSame(5_000_000_000, $operation->values_after['download_bytes']);
            $this->assertSame($operations[0]->values_after['assigned_at'], $operation->values_after['assigned_at']);
        }
        $this->assertSame($operations[3]->values_after, $operations[4]->values_before);
    }

    #[DataProvider('resetModes')]
    public function test_each_of_the_six_plan_reset_modes_applies_via_binding(string $mode): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan(['reset_mode' => $mode]);
        $neverPlan = $this->plan(['name' => '不重置套餐', 'reset_mode' => ResetMode::Never]);
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $this->assertSame($mode, $member->assignment->resetMode()->value);
        $this->put($this->url($member), $this->input($neverPlan))->assertRedirect();
        $this->assertSame(ResetMode::Never, $member->assignment->fresh()->resetMode());
    }

    public static function resetModes(): array
    {
        return array_map(fn (ResetMode $mode) => [$mode->value], ResetMode::cases());
    }

    public function test_plan_edits_apply_live_to_bound_members_without_modifying_usage_or_anchor(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan();
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 1234, 'download_bytes' => 5678])->save();
        $anchor = $assignment->assigned_at;

        $this->put(route('plans.update', $plan), [
            'name' => '已调整的套餐', 'quota_unlimited' => 0, 'quota_gib' => 20, 'reset_mode' => ResetMode::Never->value,
        ])->assertRedirect();

        $assignment->refresh();
        $this->assertSame('已调整的套餐', $assignment->planName());
        $this->assertSame(20 * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertSame(ResetMode::Never, $assignment->resetMode());
        $this->assertNull($assignment->next_reset_at);
        $this->assertSame(1234, $assignment->upload_bytes);
        $this->assertSame(5678, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $this->get($this->url($member))->assertOk()->assertSee('已调整的套餐')->assertSee('20 GiB')->assertSee('不重置');
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    public function test_unlimited_and_maximum_quota_plans_are_exact_and_custom_or_usage_fields_cannot_be_injected(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $other = User::factory()->create();
        $unlimited = $this->plan(['name' => '不限流量套餐', 'quota_gib' => null]);
        $max = $this->plan(['name' => '超大额度套餐', 'quota_gib' => 2147483647]);

        $this->put($this->url($member), [
            ...$this->input($unlimited), 'quota_unlimited' => '0', 'quota_gib' => '1', 'reset_mode' => 'never',
            'access_group_ids' => [999], 'user_id' => $other->id, 'upload_bytes' => 999, 'download_bytes' => 999,
            'assigned_at' => '2000-01-01', 'revoked_at' => now(), 'actor_id' => 999,
        ])->assertRedirect();
        $assignment = $member->assignment;
        $this->assertNull($assignment->quotaBytes());
        $this->assertSame(ResetMode::MonthlyFirstDay, $assignment->resetMode());
        $this->assertSame(0, $assignment->upload_bytes);
        $this->assertSame(0, $assignment->download_bytes);
        $this->assertNull($assignment->revoked_at);
        $this->assertNull($other->assignment);
        $this->assertSame(now()->toDateString(), $assignment->assigned_at->toDateString());

        $this->put($this->url($member), $this->input($max))->assertRedirect();
        $this->assertSame(2_305_843_008_139_952_128, $assignment->fresh()->quotaBytes());
        $this->get($this->url($member))->assertOk()->assertSee('2147483647 GiB');
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_new_or_existing_assignments_show_errors_and_preserve_data(string $field, mixed $value): void
    {
        $this->signIn(User::factory()->admin()->create());
        $plan = $this->plan();

        foreach ([false, true] as $existing) {
            $member = User::factory()->create();
            if ($existing) {
                $this->put($this->url($member), $this->input($plan))->assertRedirect();
            }
            $before = $member->assignment?->getAttributes();
            $count = MemberAssignmentOperation::count();
            $this->followingRedirects()->from($this->url($member))
                ->put($this->url($member), [...$this->input($plan), $field => $value])
                ->assertOk()->assertViewHas('errors', fn ($errors) => $errors->has($field))
                ->assertSee('请检查填写内容');
            $this->followRedirects = false;
            $this->assertSame($before, $member->assignment()->first()?->getAttributes());
            $this->assertDatabaseCount('member_assignment_operations', $count);
        }
    }

    public static function invalidInputs(): array
    {
        return [
            'no plan' => ['plan_id', null], 'missing plan' => ['plan_id', 999],
            'array plan' => ['plan_id', [1]], 'fractional plan' => ['plan_id', '1.5'],
            'invalid date' => ['expires_at', '2027-02-30T12:00'],
            'wrong date format' => ['expires_at', '2027-01-01'], 'array date' => ['expires_at', ['2027-01-01T12:00']],
            'missing timezone' => ['business_timezone', null], 'stale timezone' => ['business_timezone', 'UTC'],
            'array timezone' => ['business_timezone', ['Asia/Singapore']],
        ];
    }

    public function test_disabled_plans_cannot_be_used_for_new_switched_or_reassigned_bindings(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan(['is_active' => false]);
        $this->put($this->url($member), $this->input($plan))->assertSessionHasErrors('plan_id');
        $this->assertDatabaseCount('member_assignments', 0);
        $this->get($this->url($member))->assertOk()->assertSee('没有启用的套餐');

        $plan->update(['is_active' => true]);
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $plan->update(['is_active' => false]);
        $this->get($this->url($member))->assertOk()->assertSee('当前已停用套餐');
        $this->put($this->url($member), [...$this->input($plan), 'expires_at' => '2027-05-01T12:00'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2027-05-01 04:00:00', $member->assignment->fresh()->expires_at->toDateTimeString());

        $this->delete($this->url($member))->assertRedirect();
        $this->put($this->url($member), $this->input($plan))->assertSessionHasErrors('plan_id');
        $this->assertNotNull($member->assignment->fresh()->revoked_at);

        $active = $this->plan();
        $this->put($this->url($member), $this->input($active))->assertRedirect();
        $this->put($this->url($member), $this->input($plan))->assertSessionHasErrors('plan_id');
        $this->assertSame($active->id, $member->assignment->fresh()->plan_id);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_management_requires_an_active_admin_and_a_member_target(string $actor): void
    {
        $target = User::factory()->create();
        if ($actor !== 'guest') {
            $user = User::factory()->create([
                'is_admin' => $actor !== 'member',
                'is_active' => $actor !== 'inactive admin',
            ]);
            $this->signIn($user);
            if ($actor === 'admin target') {
                $target = $user;
            }
        }
        foreach (['get', 'put', 'delete'] as $method) {
            $response = $this->{$method}($this->url($target), $method === 'put' ? $this->input($this->plan()) : []);
            if (in_array($actor, ['member', 'admin target'])) {
                $response->assertForbidden();
            } else {
                $response->assertRedirect(route('login'));
            }
        }
        $this->assertDatabaseCount('member_assignments', 0);
        $this->assertDatabaseCount('member_assignment_operations', 0);
    }

    public static function unauthorizedActors(): array
    {
        return [['guest'], ['member'], ['inactive admin'], ['admin target']];
    }

    public function test_identical_saves_and_repeated_revocations_are_noops_and_rows_are_unique_per_member(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $userUpdatedAt = $member->updated_at;
        $plan = $this->plan();
        $this->delete($this->url($member))->assertRedirect();
        $this->assertDatabaseCount('member_assignment_operations', 0);
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $assignment = $member->assignment;
        $updatedAt = $assignment->updated_at;
        $this->travel(1)->hour();
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $this->assertTrue($updatedAt->equalTo($assignment->fresh()->updated_at));
        $this->assertTrue($userUpdatedAt->equalTo($member->fresh()->updated_at));
        $this->assertDatabaseCount('member_assignment_operations', 1);
        $this->delete($this->url($member))->assertRedirect();
        $this->delete($this->url($member))->assertRedirect();
        $this->assertDatabaseCount('member_assignment_operations', 2);

        $this->expectException(UniqueConstraintViolationException::class);
        MemberAssignment::create($assignment->only(['user_id', 'plan_id', 'assigned_at']));
    }

    #[DataProvider('mutations')]
    public function test_a_failed_operation_rolls_back_the_entire_assignment_change(string $mutation): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan();
        $otherPlan = $this->plan(['name' => '备份套餐', 'quota_gib' => 20]);
        if ($mutation !== 'assign') {
            $this->put($this->url($member), $this->input($plan))->assertRedirect();
        }
        $before = $member->assignment?->getAttributes();
        $count = MemberAssignmentOperation::count();
        $this->withoutExceptionHandling();
        MemberAssignmentOperation::creating(fn () => throw new RuntimeException('Operation unavailable'));
        try {
            if ($mutation === 'revoke') {
                $this->delete($this->url($member));
            } else {
                $this->put($this->url($member), $this->input($mutation === 'assign' ? $plan : $otherPlan));
            }
            $this->fail('The failed audit must roll back the assignment.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operation unavailable', $exception->getMessage());
        } finally {
            MemberAssignmentOperation::flushEventListeners();
        }
        $this->assertSame($before, $member->assignment()->first()?->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', $count);
    }

    public static function mutations(): array
    {
        return [['assign'], ['update'], ['revoke']];
    }

    public function test_business_timezone_dates_reject_dst_gaps_and_keep_unchanged_ambiguous_instants(): void
    {
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'America/New_York']);
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan();
        $input = [...$this->input($plan), 'business_timezone' => 'America/New_York'];
        $this->put($this->url($member), [...$input, 'expires_at' => '2027-03-14T02:30'])->assertSessionHasErrors('expires_at');
        $this->assertDatabaseCount('member_assignments', 0);
        $this->put($this->url($member), [...$input, 'expires_at' => '2027-03-14T03:30'])->assertRedirect();
        $assignment = $member->assignment;
        $this->assertSame('2027-03-14 07:30:00', $assignment->expires_at->toDateTimeString());
        $assignment->update(['expires_at' => '2027-11-07 06:30:00']);
        $this->put($this->url($member), [...$input, 'expires_at' => '2027-11-07T01:30'])->assertRedirect();
        $this->assertSame('2027-11-07 06:30:00', $assignment->fresh()->expires_at->toDateTimeString());
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_switching_plan_can_inherit_current_cycle_usage_or_reset_it_to_zero(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 10)->startOfDay());
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $planA = $this->plan(['name' => '基础共享', 'quota_gib' => 100]);
        $planB = $this->plan(['name' => '进阶共享', 'quota_gib' => 200]);
        $planC = $this->plan(['name' => '高配共享', 'quota_gib' => 500]);
        $this->signIn($admin);
        $vps = Vps::forceCreate(['name' => '切换测试 VPS', 'public_address' => 'switch.example.com']);
        $node = $this->createNode($vps, '切换测试节点');

        $this->get($this->url($member))->assertOk()->assertDontSee('name="usage_handling"', false);
        $this->put($this->url($member), $this->input($planA))->assertRedirect();
        $this->get($this->url($member))->assertOk()
            ->assertSee('更换套餐时的当前计费周期流量处理')
            ->assertSee('name="usage_handling" value="keep" checked', false)
            ->assertSee('name="usage_handling" value="reset"', false);

        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 2_000_000_000, 'download_bytes' => 3_000_000_000])->save();
        $anchor = $assignment->assigned_at;
        $daily = TrafficDailyUsage::create([
            'node_id' => $node->id, 'user_id' => $member->id, 'usage_date' => '2026-11-10',
            'upload_bytes' => 2_000_000_000, 'download_bytes' => 3_000_000_000,
        ]);

        $this->put($this->url($member), [...$this->input($planB), 'usage_handling' => 'keep'])
            ->assertRedirect($this->url($member))
            ->assertSessionHas('status', '套餐已更换，已继承当前计费周期流量记录。');

        $assignment->refresh();
        $this->assertSame($planB->id, $assignment->plan_id);
        $this->assertSame('进阶共享', $assignment->planName());
        $this->assertSame(200 * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertSame(2_000_000_000, $assignment->upload_bytes);
        $this->assertSame(3_000_000_000, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $this->assertSame('updated', MemberAssignmentOperation::orderByDesc('id')->firstOrFail()->action);

        $this->put($this->url($member), [...$this->input($planC), 'usage_handling' => 'reset'])
            ->assertRedirect($this->url($member))
            ->assertSessionHas('status', '套餐已更换，当前计费周期已用流量已重置为 0，历史流量记录和分配日期锚点保留。');

        $assignment->refresh();
        $this->assertSame($planC->id, $assignment->plan_id);
        $this->assertSame('高配共享', $assignment->planName());
        $this->assertSame(500 * MemberAssignment::BYTES_PER_GIB, $assignment->quotaBytes());
        $this->assertSame(0, $assignment->upload_bytes);
        $this->assertSame(0, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $this->assertSame(2_000_000_000, $daily->fresh()->upload_bytes);
        $this->assertSame(3_000_000_000, $daily->fresh()->download_bytes);

        $resetSwitch = MemberAssignmentOperation::orderByDesc('id')->firstOrFail();
        $this->assertSame('plan_switched_reset', $resetSwitch->action);
        $this->assertSame($planB->id, $resetSwitch->values_before['plan_id']);
        $this->assertSame($planC->id, $resetSwitch->values_after['plan_id']);
        $this->assertSame(2_000_000_000, $resetSwitch->values_before['upload_bytes']);
        $this->assertSame(3_000_000_000, $resetSwitch->values_before['download_bytes']);
        $this->assertSame(0, $resetSwitch->values_after['upload_bytes']);
        $this->assertSame(0, $resetSwitch->values_after['download_bytes']);

        $this->get('/operations?type=assignment&object_id='.$assignment->id.'&action=plan_switched_reset')->assertOk()
            ->assertSee('更换套餐并重置用量')
            ->assertViewHas('records', fn ($records) => $records->total() === 1
                && $records[0]->changes['上传（字节）'] === ['2000000000', '0']
                && $records[0]->changes['下载（字节）'] === ['3000000000', '0']);
    }

    public function test_switching_plan_with_reset_restores_access_advances_due_reset_and_links_traffic_batches(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 1)->setTime(2, 0));
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $group = AccessGroup::create(['name' => '默认组', 'is_active' => true]);
        $planA = $this->plan(['name' => '小流量', 'quota_gib' => 1, 'reset_mode' => ResetMode::MonthlyFirstDay]);
        $planB = $this->plan(['name' => '大流量', 'quota_gib' => 10, 'reset_mode' => ResetMode::MonthlyFirstDay]);
        $planA->accessGroups()->sync([$group->id]);
        $planB->accessGroups()->sync([$group->id]);
        $this->signIn($admin);
        $vps = Vps::forceCreate(['name' => '接入 VPS', 'public_address' => 'access.example.com']);
        $node = $this->createNode($vps, '接入节点', [$group->id]);
        app(MemberCredentialService::class)->create($admin, $member);
        DB::table('node_traffic_grants')->insert(['node_id' => $node->id, 'user_id' => $member->id, 'first_issued_at' => now()]);

        $this->put($this->url($member), $this->input($planA))->assertRedirect();
        $assignment = $member->assignment;
        $assignment->forceFill([
            'upload_bytes' => MemberAssignment::BYTES_PER_GIB,
            'download_bytes' => MemberAssignment::BYTES_PER_GIB,
            'next_reset_at' => now()->subHour(),
        ])->save();

        $this->assertCount(0, app(NodeAccess::class)->members($node));

        $this->put($this->url($member), [...$this->input($planB), 'usage_handling' => 'reset'])->assertRedirect();

        $assignment->refresh();
        $operation = MemberAssignmentOperation::orderByDesc('id')->firstOrFail();
        $this->assertSame('plan_switched_reset', $operation->action);
        $this->assertSame(0, $assignment->upload_bytes);
        $this->assertSame(0, $assignment->download_bytes);
        $this->assertSame('2026-11-01', $assignment->last_reset_period?->toDateString());
        $this->assertTrue($assignment->next_reset_at->gt(now()));
        $this->assertCount(1, app(NodeAccess::class)->members($node));

        app(TrafficAccounting::class)->receive($node, [
            'batch_id' => 'batch-after-switch-reset',
            'sampled_from' => now()->subMinute()->timestamp,
            'sampled_to' => now()->timestamp,
            'entries' => [['user_id' => $member->id, 'upload_bytes' => 120, 'download_bytes' => 340]],
        ]);

        $this->assertSame($operation->id, NodeTrafficBatch::sole()->entries[0]['reset_operation_id']);
        $this->assertFalse(app(MemberAssignmentService::class)->resetAutomatically($member));
        $this->assertSame(120, $assignment->fresh()->upload_bytes);
        $this->assertSame(340, $assignment->fresh()->download_bytes);
    }

    public function test_switching_plan_with_reset_handles_zero_usage_revoked_assignments_and_audit_rollback(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $planA = $this->plan(['name' => '模板一']);
        $planB = $this->plan(['name' => '模板二']);
        $planC = $this->plan(['name' => '模板三']);

        $this->put($this->url($member), $this->input($planA))->assertRedirect();
        $this->put($this->url($member), [...$this->input($planB), 'usage_handling' => 'reset'])->assertRedirect();
        $this->assertSame($planB->id, $member->assignment->fresh()->plan_id);
        $this->assertSame('updated', MemberAssignmentOperation::orderByDesc('id')->firstOrFail()->action);

        $assignment = $member->assignment->fresh();
        $anchor = $assignment->assigned_at;
        $assignment->forceFill(['upload_bytes' => 700, 'download_bytes' => 900])->save();
        $this->delete($this->url($member))->assertRedirect();

        $this->put($this->url($member), [...$this->input($planC), 'usage_handling' => 'reset'])->assertRedirect();
        $assignment->refresh();
        $this->assertNull($assignment->revoked_at);
        $this->assertSame($planC->id, $assignment->plan_id);
        $this->assertSame(0, $assignment->upload_bytes);
        $this->assertSame(0, $assignment->download_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $this->assertSame('plan_switched_reset', MemberAssignmentOperation::orderByDesc('id')->firstOrFail()->action);

        $assignment->forceFill(['upload_bytes' => 500, 'download_bytes' => 600])->save();
        $before = $assignment->fresh()->getAttributes();
        $count = MemberAssignmentOperation::count();
        $this->withoutExceptionHandling();
        MemberAssignmentOperation::creating(fn () => throw new RuntimeException('Audit unavailable'));
        try {
            $this->put($this->url($member), [...$this->input($planA), 'usage_handling' => 'reset']);
            $this->fail('A failed audit must roll back both the plan switch and the usage reset.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit unavailable', $exception->getMessage());
        } finally {
            MemberAssignmentOperation::flushEventListeners();
        }
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', $count);
    }

    #[DataProvider('invalidUsageHandlingInputs')]
    public function test_invalid_or_disallowed_usage_handling_is_rejected_and_preserves_data(bool $switching, mixed $handling): void
    {
        $this->signIn(User::factory()->admin()->create());
        $planA = $this->plan(['name' => '模板甲']);
        $planB = $this->plan(['name' => '模板乙']);
        $member = User::factory()->create();

        if ($switching) {
            $this->put($this->url($member), $this->input($planA))->assertRedirect();
            $member->assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
            $target = $planB;
        } else {
            $target = $planA;
        }

        $before = $member->assignment?->fresh()?->getAttributes();
        $count = MemberAssignmentOperation::count();

        $this->followingRedirects()->from($this->url($member))
            ->put($this->url($member), [...$this->input($target), 'usage_handling' => $handling])
            ->assertOk()
            ->assertViewHas('errors', fn ($errors) => $errors->has('usage_handling'))
            ->assertSee('请检查填写内容');

        $this->followRedirects = false;
        $this->assertSame($before, $member->assignment()->first()?->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', $count);
    }

    public static function invalidUsageHandlingInputs(): array
    {
        return [
            'reset on initial assignment' => [false, 'reset'],
            'unknown value when switching' => [true, 'clear'],
            'array value when switching' => [true, ['reset']],
            'integer value when switching' => [true, 1],
        ];
    }

    public function test_usage_handling_reset_is_rejected_when_saving_the_same_plan(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $plan = $this->plan();
        $this->put($this->url($member), $this->input($plan))->assertRedirect();
        $member->assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $before = $member->assignment->fresh()->getAttributes();

        $this->followingRedirects()->from($this->url($member))
            ->put($this->url($member), [...$this->input($plan), 'expires_at' => '2027-06-01T12:00', 'usage_handling' => 'reset'])
            ->assertOk()
            ->assertViewHas('errors', fn ($errors) => $errors->has('usage_handling'))
            ->assertSee('仅在更换套餐时可选择重置当前计费周期流量。');

        $this->assertSame($before, $member->assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    private function createNode(Vps $vps, string $name, array $accessGroupIds = []): Node
    {
        $this->post(route('nodes.store', $vps), [
            'name' => $name, 'protocol' => 'vless', 'port' => 443, 'server_name' => 'www.apple.com',
            'handshake_address' => 'www.apple.com', 'handshake_port' => 443, 'sort_order' => 0,
            'access_group_ids' => $accessGroupIds,
        ])->assertRedirect();

        return Node::where('name', $name)->sole();
    }

    private function plan(array $attributes = []): Plan
    {
        return Plan::create([...[
            'name' => '常用共享', 'quota_gib' => 100, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true,
        ], ...$attributes]);
    }

    private function input(Plan $plan): array
    {
        return [
            'plan_id' => $plan->id,
            'expires_at' => null,
            'business_timezone' => 'Asia/Singapore',
        ];
    }

    private function url(User $member): string
    {
        return route('members.assignment.edit', $member);
    }
}
