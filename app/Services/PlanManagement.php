<?php

namespace App\Services;

use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\Plan;
use App\Models\PlanOperation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PlanManagement
{
    public function __construct(private AccessGroupSelection $selection, private MemberAssignmentService $assignments)
    {
    }

    public function accessGroups(?Plan $plan = null): Builder
    {
        $ids = $plan?->accessGroups()->pluck('access_groups.id')->all() ?? [];

        return AccessGroup::where('is_active', true)->orWhereIn('id', $ids)->orderBy('name')->orderBy('id');
    }

    public function create(User $actor, array $data): Plan
    {
        return DB::transaction(function () use ($actor, $data): Plan {
            $plan = Plan::create([...$this->values($data), 'is_active' => true]);
            $ids = $this->selection->validate($data['access_group_ids'] ?? [], []);
            $plan->accessGroups()->sync($ids);
            $this->record($actor, $plan, 'created');

            return $plan;
        }, 5);
    }

    public function update(User $actor, Plan $plan, array $data): ?int
    {
        return DB::transaction(function () use ($actor, $plan, $data): ?int {
            // Acquire SQLite's writer lock before reading the existing bindings.
            $this->lock($plan);
            $before = $this->snapshot($plan);
            $ids = array_key_exists('access_group_ids', $data)
                ? $this->selection->validate($data['access_group_ids'] ?? [], $before['access_group_ids'])
                : $before['access_group_ids'];
            $plan->fill($this->values($data));
            $resetModeChanged = $plan->isDirty('reset_mode');
            $weeklyChanged = ($before['reset_mode'] === ResetMode::WeeklyMonday) !== ($plan->reset_mode === ResetMode::WeeklyMonday);
            $windowChanged = ($before['five_hour_quota_gib'] === null) !== ($plan->five_hour_quota_gib === null);

            if (! $plan->isDirty() && $ids === $before['access_group_ids']) {
                return null;
            }

            $plan->save();
            $plan->accessGroups()->sync($ids);
            if ($resetModeChanged) {
                $this->assignments->rescheduleForPlan($plan);
            }

            if ($weeklyChanged || $windowChanged) {
                $plan->assignments()->whereNull('revoked_at')->update([
                    'five_hour_started_at' => null,
                    'five_hour_used_bytes' => 0,
                ]);
            }

            return $this->record($actor, $plan, 'updated', $before);
        }, 5);
    }

    public function setActive(User $actor, Plan $plan, bool $active): ?int
    {
        return DB::transaction(function () use ($actor, $plan, $active): ?int {
            $this->lock($plan);
            $before = $this->snapshot($plan);
            $plan->is_active = $active;
            if (! $plan->isDirty()) {
                return null;
            }

            $plan->save();

            return $this->record($actor, $plan, $active ? 'enabled' : 'disabled', $before);
        }, 5);
    }

    private function lock(Plan $plan): void
    {
        DB::table('plans')->where('id', $plan->id)->update(['id' => DB::raw('id')]);
        $plan->refresh();
    }

    private function values(array $data): array
    {
        return [
            'name' => $data['name'],
            'quota_gib' => (bool) $data['quota_unlimited'] ? null : (int) $data['quota_gib'],
            'five_hour_quota_gib' => $data['reset_mode'] === ResetMode::WeeklyMonday->value && isset($data['five_hour_quota_gib'])
                ? (int) $data['five_hour_quota_gib'] : null,
            'reset_mode' => $data['reset_mode'],
        ];
    }

    private function record(User $actor, Plan $plan, string $action, ?array $before = null): int
    {
        return PlanOperation::create([
            'plan_id' => $plan->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($plan),
        ])->id;
    }

    private function snapshot(Plan $plan): array
    {
        return [
            ...$plan->only(['name', 'quota_gib', 'five_hour_quota_gib', 'reset_mode', 'is_active']),
            'access_group_ids' => $plan->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all(),
        ];
    }
}
