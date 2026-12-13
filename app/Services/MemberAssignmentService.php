<?php

namespace App\Services;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\MemberAssignmentOperation;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MemberAssignmentService
{
    public function __construct(private ResetCalendar $calendar)
    {
    }

    public function save(User $actor, User $member, array $data, bool $requireExplicitUsageHandling = false): array
    {
        return DB::transaction(function () use ($actor, $member, $data, $requireExplicitUsageHandling): array {
            $this->lockMember($member);
            $assignment = MemberAssignment::with('plan.accessGroups')->lockForUpdate()->firstOrNew(['user_id' => $member->id]);
            $now = CarbonImmutable::now();
            $setting = SiteResetSetting::findOrFail(1);
            if ($assignment->exists && $assignment->weeklyResetDue($now)) {
                $this->resetLockedAssignment($assignment, $setting, $now);
            }
            $before = $assignment->exists ? $this->snapshot($assignment) : null;
            $oldResetMode = $assignment->exists ? $assignment->plan->reset_mode : null;
            $plan = Plan::with('accessGroups')->sharedLock()->findOrFail($data['plan_id']);

            if (! $plan->is_active && (! $assignment->exists || $assignment->revoked_at || $assignment->plan_id !== $plan->id)) {
                throw ValidationException::withMessages(['plan_id' => '该套餐已停用，不能用于新的绑定或更换套餐。']);
            }

            $wasRevoked = $assignment->exists && $assignment->revoked_at !== null;
            $switchingPlan = $assignment->exists && $assignment->plan_id !== $plan->id;
            if ($switchingPlan && $requireExplicitUsageHandling && ! isset($data['usage_handling'])) {
                throw ValidationException::withMessages(['usage_handling' => '更换套餐时请选择保留或重置当前用量。']);
            }

            $usageHandling = $data['usage_handling'] ?? 'keep';
            $resetUsage = $usageHandling === 'reset';

            if ($resetUsage && ! $switchingPlan) {
                throw ValidationException::withMessages(['usage_handling' => '仅在更换套餐时可选择重置当前计费周期流量。']);
            }

            $hadUsage = $assignment->exists && ($assignment->upload_bytes !== 0 || $assignment->download_bytes !== 0 || $assignment->fiveHourUsedBytes($now) > 0);
            $timezone = $setting->business_timezone;

            if ($timezone !== $data['business_timezone']) {
                throw ValidationException::withMessages(['business_timezone' => '站点业务时区已变更，请刷新页面后重新填写到期时间。']);
            }

            $expiryInput = $data['expires_at'] ?? null;
            $expiry = $expiryInput ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $expiryInput, $timezone)->utc() : null;

            // Keep the exact instant when an unchanged local time falls in a repeated DST hour.
            if ($expiryInput && $assignment->expires_at?->setTimezone($timezone)->format('Y-m-d\TH:i') === $expiryInput) {
                $expiry = $assignment->expires_at;
            }

            $action = match (true) {
                ! $assignment->exists => 'assigned',
                $resetUsage && $hadUsage => 'plan_switched_reset',
                $wasRevoked => 'reassigned',
                default => 'updated',
            };
            if ($switchingPlan && ($resetUsage || $plan->fiveHourQuotaBytes() === null || $assignment->plan->fiveHourQuotaBytes() === null)) {
                $assignment->forceFill(['five_hour_started_at' => null, 'five_hour_used_bytes' => 0]);
            }
            $assignment->fill([
                'plan_id' => $plan->id,
                'assigned_at' => $assignment->assigned_at ?? $now,
                'expires_at' => $expiry,
                'revoked_at' => null,
            ]);
            $assignment->setRelation('plan', $plan);
            $resetModeChanged = $oldResetMode !== $plan->reset_mode;

            if ($resetUsage && $hadUsage) {
                if (! $wasRevoked && ! $resetModeChanged && $assignment->next_reset_at?->lte($now)) {
                    $this->advanceReset($assignment, $setting, $now);
                }
                $assignment->forceFill(['upload_bytes' => 0, 'download_bytes' => 0]);
            }
            if (! $assignment->exists || $resetModeChanged || $assignment->isDirty('revoked_at')) {
                $assignment->forceFill(['next_reset_at' => $this->calendar->next($assignment, $setting, $now)]);
            }

            $operationId = null;
            if ($assignment->isDirty()) {
                $assignment->save();
                $assignment->refresh()->load('plan.accessGroups');
                $operationId = $this->recordOperation($actor, $assignment, $action, $before)->id;
            }

            return [
                'assignment_id' => $assignment->id,
                'operation_id' => $operationId,
                'previous_plan_id' => $before['plan_id'] ?? null,
                'plan_id' => $assignment->plan_id,
                'switched' => $switchingPlan,
                'usage_reset' => $resetUsage,
            ];
        }, 5);
    }

    public function revoke(User $actor, User $member): ?int
    {
        return DB::transaction(function () use ($actor, $member): ?int {
            $this->lockMember($member);
            $assignment = MemberAssignment::where('user_id', $member->id)->lockForUpdate()->first();

            if ($assignment && ! $assignment->revoked_at) {
                $before = $this->snapshot($assignment);
                $assignment->forceFill(['revoked_at' => now(), 'next_reset_at' => null]);
                $assignment->save();
                $assignment->refresh();
                return $this->recordOperation($actor, $assignment, 'revoked', $before)->id;
            }

            return null;
        }, 5);
    }

    public function resetUsage(User $actor, User $member): ?int
    {
        return DB::transaction(function () use ($actor, $member): ?int {
            $this->lockMember($member);
            $assignment = MemberAssignment::where('user_id', $member->id)->lockForUpdate()->first();

            if (! $assignment) {
                throw ValidationException::withMessages(['confirm_reset' => '该成员尚未分配套餐，没有可重置的用量。']);
            }

            if ($assignment->upload_bytes !== 0 || $assignment->download_bytes !== 0 || $assignment->fiveHourUsedBytes(CarbonImmutable::now()) > 0) {
                $before = $this->snapshot($assignment);
                if ($assignment->next_reset_at?->lte(now())) {
                    $this->advanceReset($assignment, SiteResetSetting::findOrFail(1), CarbonImmutable::now());
                }
                $assignment->forceFill(['upload_bytes' => 0, 'download_bytes' => 0, 'five_hour_started_at' => null, 'five_hour_used_bytes' => 0])->save();
                $assignment->refresh();
                return $this->recordOperation($actor, $assignment, 'usage_reset', $before)->id;
            }

            return null;
        }, 5);
    }

    public function resetAutomatically(User $member): bool
    {
        return DB::transaction(function () use ($member): bool {
            $this->lockMember($member);
            $assignment = MemberAssignment::where('user_id', $member->id)->lockForUpdate()->first();
            if (! $assignment || $assignment->revoked_at) {
                return false;
            }
            return $this->resetLockedAssignment($assignment, SiteResetSetting::findOrFail(1), CarbonImmutable::now());
        }, 5);
    }

    /** Both the member and the assignment must be locked by the caller. */
    public function resetLockedAssignment(MemberAssignment $assignment, SiteResetSetting $setting, CarbonImmutable $now): bool
    {
        $next = $this->calendar->next($assignment, $setting, $now);
        if (! $assignment->next_reset_at || ! $next) {
            $assignment->forceFill(['next_reset_at' => $next]);
            if ($assignment->isDirty()) {
                $assignment->save();
            }

            return false;
        }
        if ($assignment->next_reset_at->gt($now)) {
            return false;
        }
        $before = $this->snapshot($assignment);
        $period = $this->calendar->latest($assignment, $setting, $now)->setTimezone($setting->business_timezone)->toDateString();
        if ($assignment->last_reset_period && $period <= $assignment->last_reset_period->toDateString()) {
            $assignment->forceFill(['next_reset_at' => $next])->save();

            return false;
        }
        $this->advanceReset($assignment, $setting, $now);
        $assignment->forceFill(['upload_bytes' => 0, 'download_bytes' => 0])->save();
        $assignment->refresh();
        $this->recordOperation(null, $assignment, 'auto_reset', $before);

        return true;
    }

    public function reschedule(SiteResetSetting $setting, bool $timezoneChanged): void
    {
        $now = CarbonImmutable::now();
        MemberAssignment::query()
            ->with('plan')
            ->whereNull('revoked_at')
            ->when(! $timezoneChanged, fn ($query) => $query->whereHas('plan', fn ($plan) => $plan->where('reset_mode', ResetMode::SiteDefault->value)))
            ->lockForUpdate()
            ->chunkById(100, function ($assignments) use ($setting, $now): void {
                foreach ($assignments as $assignment) {
                    $assignment->forceFill(['next_reset_at' => $this->calendar->next($assignment, $setting, $now)])->save();
                }
            });
    }

    public function rescheduleForPlan(Plan $plan): void
    {
        $setting = SiteResetSetting::findOrFail(1);
        $now = CarbonImmutable::now();
        MemberAssignment::query()
            ->where('plan_id', $plan->id)
            ->whereNull('revoked_at')
            ->lockForUpdate()
            ->chunkById(100, function ($assignments) use ($plan, $setting, $now): void {
                foreach ($assignments as $assignment) {
                    $assignment->setRelation('plan', $plan);
                    $assignment->forceFill(['next_reset_at' => $this->calendar->next($assignment, $setting, $now)])->save();
                }
            });
    }

    private function advanceReset(MemberAssignment $assignment, SiteResetSetting $setting, CarbonImmutable $now): void
    {
        $period = $this->calendar->latest($assignment, $setting, $now)?->setTimezone($setting->business_timezone)->toDateString();
        $last = $assignment->last_reset_period?->toDateString();
        $assignment->forceFill(['last_reset_period' => $last && $last > $period ? $last : $period]);
        $assignment->forceFill(['next_reset_at' => $this->calendar->next($assignment, $setting, $now)]);
    }

    private function lockMember(User $member): void
    {
        // SQLite ignores FOR UPDATE; acquire its writer lock before reading the assignment.
        DB::table('users')->where('id', $member->id)->update(['id' => DB::raw('id')]);
        abort_if($member->fresh()?->is_admin ?? true, 403);
    }

    private function snapshot(MemberAssignment $assignment): array
    {
        $assignment->loadMissing('plan.accessGroups');

        return [
            ...$assignment->only(['user_id', 'plan_id', 'upload_bytes', 'download_bytes', 'assigned_at', 'expires_at', 'revoked_at', 'next_reset_at', 'last_reset_period']),
            ...($assignment->plan->fiveHourQuotaBytes() !== null ? [
                'five_hour_quota_bytes' => $assignment->plan->fiveHourQuotaBytes(),
                'five_hour_started_at' => $assignment->five_hour_started_at,
                'five_hour_used_bytes' => $assignment->five_hour_used_bytes,
            ] : []),
            'plan_name' => $assignment->plan->name,
            'quota_bytes' => $assignment->quotaBytes(),
            'reset_mode' => $assignment->plan->reset_mode->value,
            'access_group_ids' => $assignment->plan->accessGroups->sortBy('id')->pluck('id')->values()->all(),
        ];
    }

    private function recordOperation(?User $actor, MemberAssignment $assignment, string $action, ?array $before): MemberAssignmentOperation
    {
        return MemberAssignmentOperation::create([
            'assignment_id' => $assignment->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($assignment),
        ]);
    }
}
