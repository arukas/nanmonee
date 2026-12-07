<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignmentOperation;
use App\Models\Plan;
use App\Models\PlanOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class AccessGroupBindingTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    public function test_members_live_bind_plan_access_groups_and_updates_preserve_usage(): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$common, $test, $extra] = $this->createGroups();
        $this->post(route('plans.store'), [...$this->planInput(), 'access_group_ids' => [$test->id, $common->id]])->assertRedirect();
        $plan = Plan::sole();
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->put(route('members.assignment.update', $first), $this->assignmentInput($plan))->assertRedirect();
        $this->put(route('members.assignment.update', $second), [...$this->assignmentInput($plan), 'access_group_ids' => [$extra->id]])->assertRedirect();

        $assignment = $first->assignment;
        $assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $before = $assignment->getAttributes();
        $otherBefore = $second->assignment->getAttributes();

        $this->get(route('members.usage', $first))->assertOk()->assertSee('普通共享')->assertSee('测试节点')->assertDontSee('额外节点');
        $this->get(route('members.usage', $second))->assertOk()->assertSee('普通共享')->assertSee('测试节点')->assertDontSee('额外节点');

        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => [$extra->id]])->assertRedirect();
        $this->assertSame([$extra->id], $this->ids($plan));
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertSame($otherBefore, $second->assignment->fresh()->getAttributes());

        $this->get(route('members.assignment.edit', $first))->assertOk()->assertSee('额外节点')->assertDontSee('测试节点');
        $this->get(route('members.usage', $first))->assertOk()->assertSee('额外节点')->assertDontSee('普通共享');

        $planOperations = PlanOperation::orderBy('id')->get();
        $this->assertSame([$common->id, $test->id], $planOperations[0]->values_after['access_group_ids']);
        $this->assertSame([$common->id, $test->id], $planOperations[1]->values_before['access_group_ids']);
        $this->assertSame([$extra->id], $planOperations[1]->values_after['access_group_ids']);
    }

    public function test_explicit_empty_selections_clear_plan_bindings_and_omitted_fields_preserve_existing_bindings(): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$group] = $this->createGroups();
        $plan = $this->plan([$group->id]);
        $member = User::factory()->create();
        $this->put(route('members.assignment.update', $member), $this->assignmentInput($plan))->assertRedirect();
        $this->put(route('plans.update', $plan), $this->planInput())->assertRedirect();
        $this->assertSame([$group->id], $this->ids($plan));
        $this->assertDatabaseCount('plan_operations', 0);

        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => ''])->assertRedirect();
        $this->assertSame([], $this->ids($plan));
        $this->get(route('members.usage', $member))->assertOk()->assertSee('未配置访问组');
    }

    public function test_reordering_selections_is_a_noop_and_failed_input_keeps_the_selection_visible(): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$first, $second] = $this->createGroups();
        $plan = $this->plan([$first->id, $second->id]);
        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => [$second->id, $first->id]])->assertRedirect();
        $this->assertDatabaseCount('plan_operations', 0);
        $this->from(route('plans.edit', $plan))->put(route('plans.update', $plan), [...$this->planInput(), 'quota_gib' => -1, 'access_group_ids' => [$second->id]])->assertSessionHasErrors('quota_gib');
        $this->get(route('plans.edit', $plan))->assertOk()
            ->assertSee('value="'.$second->id.'" checked', false)->assertDontSee('value="'.$first->id.'" checked', false);
    }

    public function test_disabled_groups_can_only_be_retained_on_plans_and_cannot_be_newly_added(): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$group] = $this->createGroups();
        $plan = $this->plan([$group->id]);
        $group->update(['is_active' => false]);

        $this->get(route('plans.edit', $plan))->assertOk()->assertSee('已停用，可保留或移除');
        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => [$group->id]])->assertRedirect();
        $this->assertSame([$group->id], $this->ids($plan));

        $this->post(route('plans.store'), [...$this->planInput(), 'access_group_ids' => [$group->id]])->assertSessionHasErrors('access_group_ids');
        $this->assertDatabaseCount('plans', 1);

        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => null])->assertRedirect();
        $this->assertSame([], $this->ids($plan));
        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => [$group->id]])->assertSessionHasErrors('access_group_ids');
    }

    public function test_switching_plans_revoking_and_resetting_reflect_bound_plan_groups_and_keep_usage(): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$first, $second] = $this->createGroups();
        $plan = $this->plan([$first->id]);
        $otherPlan = $this->plan([$second->id]);
        $member = User::factory()->create();
        $this->put(route('members.assignment.update', $member), $this->assignmentInput($plan))->assertRedirect();
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 111, 'download_bytes' => 222])->save();
        $anchor = $assignment->assigned_at;

        $this->put(route('members.assignment.update', $member), $this->assignmentInput($otherPlan))->assertRedirect();
        $this->assertSame([$second->id], $this->ids($assignment->fresh()->plan));
        $this->assertSame([$second->id], MemberAssignmentOperation::latest('id')->firstOrFail()->values_after['access_group_ids']);

        $this->delete(route('members.assignment.revoke', $member))->assertRedirect();
        $otherPlan->accessGroups()->sync([$first->id]);
        $this->put(route('members.assignment.update', $member), $this->assignmentInput($otherPlan))->assertRedirect();
        $this->assertSame([$first->id], $this->ids($assignment->fresh()->plan));
        $this->assertSame(111, $assignment->fresh()->upload_bytes);
        $this->assertTrue($anchor->equalTo($assignment->fresh()->assigned_at));

        $this->post(route('members.assignment.usage.reset', $member), ['confirm_reset' => 1])->assertRedirect();
        $this->assertSame([$first->id], MemberAssignmentOperation::latest('id')->firstOrFail()->values_after['access_group_ids']);
    }

    #[DataProvider('invalidSelections')]
    public function test_invalid_group_payloads_do_not_change_any_plan_bindings_or_records(mixed $ids): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$group] = $this->createGroups();
        $plan = $this->plan([$group->id]);
        $this->post(route('plans.store'), [...$this->planInput(), 'access_group_ids' => $ids])->assertSessionHasErrors();
        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => $ids])->assertSessionHasErrors();
        $this->assertSame([$group->id], $this->ids($plan));
        $this->assertDatabaseCount('plans', 1);
        $this->assertDatabaseCount('plan_operations', 0);
    }

    public static function invalidSelections(): array
    {
        return [['all'], [[[1]]], [[99999]], [[-1]], [['invalid']], [[1, '1']]];
    }

    #[DataProvider('failedMutations')]
    public function test_failed_operation_records_roll_back_plan_group_changes(string $mutation): void
    {
        $this->signIn(User::factory()->admin()->create());
        [$first, $second] = $this->createGroups();
        $plan = $this->plan([$first->id]);
        $this->withoutExceptionHandling();
        PlanOperation::creating(fn () => throw new RuntimeException('History unavailable'));
        try {
            match ($mutation) {
                'plan create' => $this->post(route('plans.store'), [...$this->planInput(), 'access_group_ids' => [$second->id]]),
                'plan update' => $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => [$second->id]]),
            };
            $this->fail('Binding changes must roll back with their operation record.');
        } catch (RuntimeException $exception) {
            $this->assertSame('History unavailable', $exception->getMessage());
        } finally {
            PlanOperation::flushEventListeners();
        }
        $this->assertSame([$first->id], $this->ids($plan));
        $this->assertDatabaseCount('plans', 1);
        $this->assertDatabaseCount('plan_operations', 0);
    }

    public static function failedMutations(): array
    {
        return [['plan create'], ['plan update']];
    }

    public function test_members_see_only_their_bound_plan_groups_and_cannot_change_bindings(): void
    {
        [$first, $second] = $this->createGroups();
        $plan = $this->plan([$first->id]);
        $member = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin)->put(route('members.assignment.update', $member), $this->assignmentInput($plan))->assertRedirect();
        $this->signIn($member)->get(route('usage'))->assertOk()->assertSee($first->name)->assertDontSee($second->name);
        $this->put(route('plans.update', $plan), [...$this->planInput(), 'access_group_ids' => [$second->id]])->assertForbidden();
        $this->put(route('members.assignment.update', $member), $this->assignmentInput($plan))->assertForbidden();
        $this->assertSame([$first->id], $this->ids($plan));
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    public function test_group_references_and_duplicate_bindings_are_enforced_by_the_database(): void
    {
        [$group] = $this->createGroups();
        $plan = $this->plan([$group->id]);
        $this->assertForeignKeyRestriction($this->assertDatabaseRestricts(fn () => $group->delete(), 'Bound groups must not be deleted.'));
        $this->assertUniqueViolation($this->assertDatabaseRestricts(fn () => $plan->accessGroups()->attach($group->id), 'Duplicate bindings must not be inserted.'));
        $this->assertSame([$group->id], $this->ids($plan));
    }

    private function createGroups(): array
    {
        return array_map(fn ($name) => AccessGroup::create(['name' => $name, 'is_active' => true]), ['普通共享', '测试节点', '额外节点']);
    }

    private function plan(array $ids): Plan
    {
        $plan = Plan::create(['name' => '共享套餐', 'quota_gib' => 100, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);
        $plan->accessGroups()->sync($ids);

        return $plan;
    }

    private function ids(Plan $model): array
    {
        return $model->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all();
    }

    private function planInput(): array
    {
        return ['name' => '共享套餐', 'quota_unlimited' => 0, 'quota_gib' => 100, 'reset_mode' => 'monthly_first_day'];
    }

    private function assignmentInput(Plan $plan): array
    {
        return ['plan_id' => $plan->id, 'expires_at' => null, 'business_timezone' => 'Asia/Singapore'];
    }
}
