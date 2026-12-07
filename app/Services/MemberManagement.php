<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserOperation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class MemberManagement
{
    public const SEARCH_RULES = ['nullable', 'string', 'max:50'];

    public function search(string $query): Builder
    {
        return User::query()
            ->with('assignment.plan')
            ->where('is_admin', false)
            ->when($query !== '', fn ($builder) => $builder->where(fn ($builder) => $builder
                ->whereLike('username', '%'.$query.'%')
                ->orWhereLike('name', '%'.$query.'%')))
            ->latest('id');
    }

    public function create(User $actor, array $data, MemberCredentialService $credentials): User
    {
        $data['password'] = Hash::make($data['password']);

        return DB::transaction(function () use ($actor, $data, $credentials): User {
            $member = User::create($data);
            $credentials->create($actor, $member);
            UserOperation::record($member->refresh(), $actor, 'created', null);

            return $member;
        }, 5);
    }

    public function setActive(User $actor, User $member, bool $active): void
    {
        $this->update($actor, $member, $active ? 'enabled' : 'disabled', ['is_active' => $active]);
    }

    public function resetPassword(User $actor, User $member, string $password): void
    {
        $this->update($actor, $member, 'password_reset', [
            'password' => Hash::make($password),
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ]);
    }

    private function update(User $actor, User $member, string $action, array $changes): void
    {
        DB::transaction(function () use ($actor, $member, $action, $changes): void {
            // SQLite needs a write before reading the latest account state.
            DB::table('users')->where('id', $member->id)->update(['id' => DB::raw('id')]);
            Gate::forUser($actor)->authorize('update', $member->refresh());
            $before = UserOperation::snapshot($member);
            $member->increment('auth_version', 1, $changes);
            UserOperation::record($member->refresh(), $actor, $action, $before);
        }, 5);
    }
}
