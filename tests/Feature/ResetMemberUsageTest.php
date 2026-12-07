<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\MemberAssignmentOperation;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Services\MemberAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ResetMemberUsageTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('assignmentStates')]
    public function test_a_confirmed_reset_preserves_entitlements_history_and_other_members(string $state): void
    {
        $this->travelTo(now()->setDate(2026, 10, 16)->startOfDay());
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create(['is_active' => $state !== 'inactive']);
        $assignment = $this->assignment($actor, $member);
        $assignment->update(match ($state) {
            'unlimited' => ['quota_bytes' => null],
            'zero quota' => ['quota_bytes' => 0],
            'expired' => ['expires_at' => now()->subDay()],
            'revoked' => ['revoked_at' => now()->subDay()],
            'upload only' => ['download_bytes' => 0],
            'download only' => ['upload_bytes' => 0],
            default => [],
        });
        $assignment->plan->update(['is_active' => false]);
        $other = $this->assignment($actor, User::factory()->create());
        $before = $assignment->fresh()->getAttributes();
        $otherBefore = $other->getAttributes();
        $memberBefore = $member->fresh()->getAttributes();
        $settingsBefore = SiteResetSetting::findOrFail(1)->getAttributes();
        $history = MemberAssignmentOperation::all()->toArray();
        $this->travel(1)->hour();
        $this->signIn($actor)->get(route('members.assignment.edit', $member))
            ->assertOk()->assertSee('手动重置当前用量')->assertSee($this->url($member));

        $this->post($this->url($member), [
            'confirm_reset' => '1', 'user_id' => $other->user_id, 'actor_id' => $other->user_id,
            'upload_bytes' => 999, 'download_bytes' => 999, 'quota_bytes' => 0,
            'assigned_at' => '2030-01-01', 'revoked_at' => null, 'reset_mode' => 'monthly_first_day',
        ])->assertRedirect(route('members.assignment.edit', $member))->assertSessionHasNoErrors();

        $after = $assignment->fresh()->getAttributes();
        $this->assertSame([...$before, 'upload_bytes' => 0, 'download_bytes' => 0, 'updated_at' => now()->toDateTimeString()], $after);
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertSame($memberBefore, $member->fresh()->getAttributes());
        $this->assertSame($settingsBefore, SiteResetSetting::findOrFail(1)->getAttributes());
        $this->assertSame($history, MemberAssignmentOperation::orderBy('id')->limit(2)->get()->toArray());
        $operation = MemberAssignmentOperation::orderByDesc('id')->firstOrFail();
        $this->assertSame('usage_reset', $operation->action);
        $this->assertSame($actor->id, $operation->actor_id);
        $this->assertSame($assignment->id, $operation->assignment_id);
        $this->assertSame($member->id, $operation->values_before['user_id']);
        $this->assertSame($before['upload_bytes'], $operation->values_before['upload_bytes']);
        $this->assertSame($before['download_bytes'], $operation->values_before['download_bytes']);
        $this->assertSame([...$operation->values_before, 'upload_bytes' => 0, 'download_bytes' => 0], $operation->values_after);
        $this->assertTrue($operation->created_at->equalTo(now()));
        $this->assertDatabaseCount('member_assignment_operations', 3);
    }

    public static function assignmentStates(): array
    {
        return [['active'], ['unlimited'], ['zero quota'], ['expired'], ['revoked'], ['inactive'], ['upload only'], ['download only']];
    }

    #[DataProvider('invalidConfirmations')]
    public function test_a_reset_requires_server_side_confirmation(mixed $confirmation): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        $assignment = $this->assignment($actor, $member);
        $before = $assignment->getAttributes();
        $page = route('members.assignment.edit', $member);
        $this->signIn($actor)->followingRedirects()->from($page)->post($this->url($member), ['confirm_reset' => $confirmation])
            ->assertOk()->assertViewHas('errors', fn ($errors) => $errors->has('confirm_reset'))
            ->assertSee('请先确认清零该成员的当前上传和下载用量。');
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    public static function invalidConfirmations(): array
    {
        return [[null], ['0'], [false], ['invalid'], [['1']]];
    }

    public function test_unassigned_members_have_no_reset_form_and_cannot_be_reset(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $member = User::factory()->create();
        $page = route('members.assignment.edit', $member);
        $this->get($page)->assertOk()->assertDontSee($this->url($member));
        $this->followingRedirects()->from($page)->post($this->url($member), ['confirm_reset' => '1'])
            ->assertOk()->assertViewHas('errors', fn ($errors) => $errors->has('confirm_reset'))
            ->assertSee('该成员尚未分配套餐，没有可重置的用量。');
        $this->assertDatabaseCount('member_assignments', 0);
        $this->assertDatabaseCount('member_assignment_operations', 0);
    }

    public function test_zero_usage_and_repeated_resets_do_not_change_timestamps_or_add_history(): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        $assignment = $this->assignment($actor, $member);
        $this->signIn($actor)->post($this->url($member), ['confirm_reset' => '1'])->assertRedirect();
        $before = $assignment->fresh()->getAttributes();
        $history = MemberAssignmentOperation::all()->toArray();
        $this->travel(1)->hour();
        $this->post($this->url($member), ['confirm_reset' => '1'])->assertRedirect();
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertSame($history, MemberAssignmentOperation::all()->toArray());
    }

    #[DataProvider('unauthorizedActors')]
    public function test_only_an_active_admin_can_reset_a_member(string $actorType): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $assignment = $this->assignment($admin, $member);
        $before = $assignment->getAttributes();
        if ($actorType !== 'guest') {
            $actor = User::factory()->create([
                'is_admin' => $actorType !== 'member',
                'is_active' => $actorType !== 'inactive admin',
            ]);
            $this->signIn($actor);
        }
        $response = $this->post($this->url($actorType === 'admin target' ? $admin : $member), ['confirm_reset' => '1']);
        if (in_array($actorType, ['member', 'admin target'])) {
            $response->assertForbidden();
        } else {
            $response->assertRedirect(route('login'));
        }
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    public static function unauthorizedActors(): array
    {
        return [['guest'], ['member'], ['inactive admin'], ['admin target']];
    }

    public function test_an_audit_failure_rolls_back_both_counters(): void
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        $assignment = $this->assignment($actor, $member);
        $before = $assignment->getAttributes();
        $this->signIn($actor)->withoutExceptionHandling();
        MemberAssignmentOperation::creating(fn () => throw new RuntimeException('Audit unavailable'));
        try {
            $this->post($this->url($member), ['confirm_reset' => '1']);
            $this->fail('A failed audit must roll back the reset.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit unavailable', $exception->getMessage());
        } finally {
            MemberAssignmentOperation::flushEventListeners();
        }
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertDatabaseCount('member_assignment_operations', 1);
    }

    private function assignment(User $actor, User $member): MemberAssignment
    {
        $plan = Plan::create(['name' => '重置验收套餐', 'quota_gib' => 100, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        app(MemberAssignmentService::class)->save($actor, $member, [
            'plan_id' => $plan->id, 'quota_unlimited' => false, 'quota_gib' => 100,
            'reset_mode' => 'never', 'expires_at' => '2027-12-31T23:59', 'business_timezone' => 'Asia/Singapore',
        ]);
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 3_000_000_000, 'download_bytes' => 5_000_000_000, 'assigned_at' => '2024-02-29 12:34:56'])->save();

        return $assignment->fresh();
    }

    private function url(User $member): string
    {
        return route('members.assignment.usage.reset', $member);
    }
}
