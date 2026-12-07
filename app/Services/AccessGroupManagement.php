<?php

namespace App\Services;

use App\Models\AccessGroup;
use App\Models\AccessGroupOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccessGroupManagement
{
    public function create(User $actor, string $name): AccessGroup
    {
        return DB::transaction(function () use ($actor, $name): AccessGroup {
            $group = AccessGroup::create(['name' => $name, 'is_active' => true]);
            $this->record($actor, $group, 'created');

            return $group;
        }, 5);
    }

    public function rename(User $actor, AccessGroup $group, string $name): ?int
    {
        return $this->update($actor, $group, 'updated', ['name' => $name]);
    }

    public function setActive(User $actor, AccessGroup $group, bool $active): ?int
    {
        return $this->update($actor, $group, $active ? 'enabled' : 'disabled', ['is_active' => $active]);
    }

    private function update(User $actor, AccessGroup $group, string $action, array $values): ?int
    {
        return DB::transaction(function () use ($actor, $group, $action, $values): ?int {
            DB::table('access_groups')->where('id', $group->id)->update(['id' => DB::raw('id')]);
            $group->refresh();
            $before = $group->only(['name', 'is_active']);
            $group->fill($values);
            if (! $group->isDirty()) {
                return null;
            }

            $group->save();

            return $this->record($actor, $group, $action, $before);
        }, 5);
    }

    private function record(User $actor, AccessGroup $group, string $action, ?array $before = null): int
    {
        return AccessGroupOperation::create([
            'access_group_id' => $group->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $group->only(['name', 'is_active']),
        ])->id;
    }
}
