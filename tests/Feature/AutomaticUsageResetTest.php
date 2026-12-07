<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignmentOperation;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\SiteResetSettingOperation;
use App\Models\User;
use App\Services\MemberAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AutomaticUsageResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-01-15T12:34:56Z'));
    }

    #[DataProvider('resetModes')]
    public function test_all_six_modes_handle_delayed_execution_and_repeated_checks(string $mode): void
    {
        [, $member, , $assignment] = $this->assignment($mode);
        if ($mode === 'never') {
            $before = $assignment->getAttributes();
            $this->travel(2)->years();
            $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
            $this->assertSame($before, $assignment->fresh()->getAttributes());
            $this->assertDatabaseCount('member_assignment_operations', 1);

            return;
        }
        $due = $assignment->next_reset_at;
        $this->travelTo($due->subSecond());
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $before = $assignment->fresh()->getAttributes();
        $this->travelTo($due->addMinutes(45));
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 1 个分配。')->assertSuccessful();
        $assignment->refresh();
        $this->assertSame(0, $assignment->upload_bytes);
        $this->assertSame(0, $assignment->download_bytes);
        $this->assertTrue($assignment->next_reset_at->gt(now()));
        $this->assertSame($due->setTimezone('Asia/Singapore')->toDateString(), $assignment->last_reset_period->toDateString());
        $after = $assignment->getAttributes();
        foreach (['user_id', 'plan_id', 'assigned_at', 'expires_at', 'revoked_at', 'created_at'] as $field) {
            $this->assertSame($before[$field], $after[$field]);
        }
        $reset = MemberAssignmentOperation::where('action', 'auto_reset')->sole();
        $this->assertNull($reset->actor_id);
        $this->assertNull($reset->actor);
        $this->assertSame($member->id, $reset->values_before['user_id']);
        $this->assertSame(3_000_000_000, $reset->values_before['upload_bytes']);
        $this->assertSame(5_000_000_000, $reset->values_before['download_bytes']);
        $this->assertSame($due->toJSON(), $reset->values_before['next_reset_at']);
        $this->assertSame($assignment->next_reset_at->toJSON(), $reset->values_after['next_reset_at']);
        $this->assertTrue($reset->created_at->equalTo(now()));
        $assignment->forceFill(['upload_bytes' => 7, 'download_bytes' => 9])->save();
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $this->assertSame(7, $assignment->fresh()->upload_bytes);
        $this->assertSame(9, $assignment->fresh()->download_bytes);
        $this->assertDatabaseCount('member_assignment_operations', 2);
    }

    public static function resetModes(): array
    {
        return array_map(fn (ResetMode $mode) => [$mode->value], ResetMode::cases());
    }

    public function test_a_long_outage_catches_up_once_and_restores_the_next_calendar_boundary(): void
    {
        [, , , $assignment] = $this->assignment('monthly_assignment_day');
        $anchor = $assignment->assigned_at;
        $this->travelTo(CarbonImmutable::parse('2026-06-30T12:00:00Z'));
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 1 个分配。')->assertSuccessful();
        $assignment->refresh();
        $this->assertSame('2026-06-15', $assignment->last_reset_period->toDateString());
        $this->assertSame('2026-07-14 16:00:00', $assignment->next_reset_at->toDateTimeString());
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
        $this->assertDatabaseCount('member_assignment_operations', 2);
    }

    public function test_plan_rule_changes_reschedule_bound_members_without_clearing_or_accepting_scheduler_fields(): void
    {
        [$actor, $member, $plan, $assignment] = $this->assignment();
        $oldNext = $assignment->next_reset_at;
        $this->travelTo(CarbonImmutable::parse('2026-03-20T12:00:00Z'));
        $this->signIn($actor)->get(route('members.assignment.edit', $member))->assertOk()->assertSee('已到期，待检查');
        $this->put(route('plans.update', $plan), [
            'name' => $plan->name, 'quota_unlimited' => 0, 'quota_gib' => 150, 'reset_mode' => 'monthly_first_day',
        ])->assertRedirect();
        $this->assertTrue($oldNext->equalTo($assignment->fresh()->next_reset_at));
        $this->put(route('plans.update', $plan), [
            'name' => $plan->name, 'quota_unlimited' => 0, 'quota_gib' => 150, 'reset_mode' => 'yearly_first_day',
            'next_reset_at' => '2000-01-01', 'last_reset_period' => '2100-01-01',
        ])->assertRedirect();
        $assignment->refresh();
        $this->assertSame('2026-12-31 16:00:00', $assignment->next_reset_at->toDateTimeString());
        $this->assertSame(3_000_000_000, $assignment->upload_bytes);
        $this->assertSame(5_000_000_000, $assignment->download_bytes);
        $this->assertNull($assignment->last_reset_period);
        $this->get(route('members.assignment.edit', $member))->assertOk()->assertDontSee('已到期，待检查');
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
    }

    public function test_site_default_changes_only_reschedule_followers_and_timezone_changes_reschedule_every_rule(): void
    {
        [$actor, , , $follower] = $this->assignment('site_default');
        [, , , $explicit] = $this->assignment();
        $explicitBefore = $explicit->getAttributes();
        $this->signIn($actor)->put(route('settings.reset.update'), ['default_reset_mode' => 'yearly_first_day', 'business_timezone' => 'Asia/Singapore'])->assertRedirect();
        $this->assertSame('2026-12-31 16:00:00', $follower->fresh()->next_reset_at->toDateTimeString());
        $this->assertSame($explicitBefore, $explicit->fresh()->getAttributes());
        $this->put(route('settings.reset.update'), ['default_reset_mode' => 'yearly_first_day', 'business_timezone' => 'America/New_York'])->assertRedirect();
        $this->assertSame('2027-01-01 05:00:00', $follower->fresh()->next_reset_at->toDateTimeString());
        $this->assertSame('2026-02-01 05:00:00', $explicit->fresh()->next_reset_at->toDateTimeString());
        foreach ([$follower, $explicit] as $assignment) {
            $this->assertSame(3_000_000_000, $assignment->fresh()->upload_bytes);
            $this->assertSame(5_000_000_000, $assignment->fresh()->download_bytes);
        }
        $this->put(route('settings.reset.update'), ['default_reset_mode' => 'never', 'business_timezone' => 'America/New_York'])->assertRedirect();
        $this->assertNull($follower->fresh()->next_reset_at);
        $this->assertNotNull($explicit->fresh()->next_reset_at);
    }

    public function test_a_site_audit_failure_also_rolls_back_rescheduled_assignments(): void
    {
        [$actor, , , $assignment] = $this->assignment('site_default');
        $before = $assignment->getAttributes();
        $settings = SiteResetSetting::findOrFail(1)->getAttributes();
        SiteResetSettingOperation::creating(fn () => throw new RuntimeException('Settings audit unavailable'));
        $this->signIn($actor)->withoutExceptionHandling();
        try {
            $this->put(route('settings.reset.update'), ['default_reset_mode' => 'never', 'business_timezone' => 'UTC']);
            $this->fail('The settings audit failure must roll back rescheduling.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Settings audit unavailable', $exception->getMessage());
        } finally {
            SiteResetSettingOperation::flushEventListeners();
        }
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertSame($settings, SiteResetSetting::findOrFail(1)->getAttributes());
    }

    public function test_revocation_pauses_resets_and_reassignment_retains_usage_with_a_future_boundary(): void
    {
        [$actor, $member, $plan, $assignment] = $this->assignment();
        $anchor = $assignment->assigned_at;
        $this->signIn($actor)->delete(route('members.assignment.revoke', $member))->assertRedirect();
        $this->assertNull($assignment->fresh()->next_reset_at);
        $this->travelTo(CarbonImmutable::parse('2026-06-20T12:00:00Z'));
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $this->put(route('members.assignment.update', $member), $this->input($plan))->assertRedirect();
        $assignment->refresh();
        $this->assertSame('2026-06-30 16:00:00', $assignment->next_reset_at->toDateTimeString());
        $this->assertSame(3_000_000_000, $assignment->upload_bytes);
        $this->assertTrue($anchor->equalTo($assignment->assigned_at));
    }

    public function test_a_manual_reset_covers_a_pending_period_without_clearing_later_usage_again(): void
    {
        [$actor, $member, , $assignment] = $this->assignment();
        $due = $assignment->next_reset_at;
        $this->travelTo($due->addMinutes(20));
        $this->signIn($actor)->post(route('members.assignment.usage.reset', $member), ['confirm_reset' => '1'])->assertRedirect();
        $assignment->refresh();
        $this->assertSame('2026-02-01', $assignment->last_reset_period->toDateString());
        $assignment->forceFill(['upload_bytes' => 11, 'download_bytes' => 22])->save();
        $this->travelTo($due->addHour());
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $this->assertSame(11, $assignment->fresh()->upload_bytes);
        $this->assertDatabaseCount('member_assignment_operations', 2);
    }

    public function test_zero_usage_consumes_the_period_and_legacy_rows_are_initialized_without_clearing(): void
    {
        [, , , $assignment] = $this->assignment();
        $assignment->forceFill(['next_reset_at' => null])->save();
        $this->travelTo(CarbonImmutable::parse('2026-05-15T12:00:00Z'));
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $assignment->refresh();
        $this->assertSame('2026-05-31 16:00:00', $assignment->next_reset_at->toDateTimeString());
        $this->assertSame(3_000_000_000, $assignment->upload_bytes);
        $assignment->forceFill(['upload_bytes' => 0, 'download_bytes' => 0])->save();
        $this->travelTo($assignment->next_reset_at);
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 1 个分配。')->assertSuccessful();
        $assignment->refresh()->forceFill(['upload_bytes' => 33])->save();
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $this->assertSame(33, $assignment->fresh()->upload_bytes);
        $this->assertDatabaseCount('member_assignment_operations', 2);
    }

    public function test_a_failed_assignment_keeps_its_usage_and_does_not_block_others_or_retry(): void
    {
        [, , , $failed] = $this->assignment();
        [, , , $healthy] = $this->assignment();
        $this->travelTo($failed->next_reset_at->addHour());
        $before = $failed->getAttributes();
        MemberAssignmentOperation::creating(function ($operation) use ($failed): void {
            if ($operation->action === 'auto_reset' && $operation->assignment_id === $failed->id) {
                throw new RuntimeException('Reset audit unavailable');
            }
        });
        try {
            $this->artisan('usage:reset-due')->expectsOutput('分配 '.$failed->id.' 自动重置失败，保留原用量，等待下次重试。')
                ->expectsOutput('自动重置 1 个分配。')->assertFailed();
        } finally {
            MemberAssignmentOperation::flushEventListeners();
        }
        $this->assertSame($before, $failed->fresh()->getAttributes());
        $this->assertSame(0, $healthy->fresh()->upload_bytes);
        $healthy->forceFill(['upload_bytes' => 55])->save();
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 1 个分配。')->assertSuccessful();
        $this->assertSame(0, $failed->fresh()->upload_bytes);
        $this->assertSame(55, $healthy->fresh()->upload_bytes);
        $this->assertDatabaseCount('member_assignment_operations', 4);
    }

    public function test_timezone_changes_and_clock_rollback_do_not_replay_a_consumed_calendar_date(): void
    {
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'UTC']);
        [$actor, , , $assignment] = $this->assignment();
        $this->travelTo(CarbonImmutable::parse('2026-02-01T01:00:00Z'));
        $this->artisan('usage:reset-due')->assertSuccessful();
        $assignment->refresh()->forceFill(['upload_bytes' => 77])->save();
        $this->signIn($actor)->put(route('settings.reset.update'), ['default_reset_mode' => 'monthly_first_day', 'business_timezone' => 'America/New_York'])->assertRedirect();
        $this->assertSame('2026-03-01 05:00:00', $assignment->fresh()->next_reset_at->toDateTimeString());
        $this->travelTo(CarbonImmutable::parse('2026-02-01T06:00:00Z'));
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2026-01-15T00:00:00Z'));
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 0 个分配。')->assertSuccessful();
        $this->assertSame(77, $assignment->fresh()->upload_bytes);
    }

    public function test_inactive_expired_and_unlimited_assignments_reset_without_restoring_access(): void
    {
        [, $member, $plan, $assignment] = $this->assignment();
        $member->forceFill(['is_active' => false])->save();
        $plan->update(['quota_gib' => null]);
        $assignment->update(['expires_at' => now()->subDay()]);
        $this->travelTo($assignment->next_reset_at->addHour());
        $this->artisan('usage:reset-due')->expectsOutput('自动重置 1 个分配。')->assertSuccessful();
        $this->assertFalse($member->fresh()->is_active);
        $this->assertTrue($assignment->fresh()->expires_at->isPast());
        $this->assertNull($assignment->fresh()->quotaBytes());
        $this->assertSame(0, $assignment->fresh()->upload_bytes);
    }

    private function assignment(string $mode = 'monthly_first_day'): array
    {
        $actor = User::factory()->admin()->create();
        $member = User::factory()->create();
        $plan = Plan::create(['name' => '自动重置验收', 'quota_gib' => 100, 'reset_mode' => $mode, 'is_active' => true]);
        app(MemberAssignmentService::class)->save($actor, $member, $this->input($plan));
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 3_000_000_000, 'download_bytes' => 5_000_000_000])->save();

        return [$actor, $member, $plan, $assignment->fresh()];
    }

    private function input(Plan $plan): array
    {
        return ['plan_id' => $plan->id, 'expires_at' => null, 'business_timezone' => SiteResetSetting::findOrFail(1)->business_timezone];
    }
}
