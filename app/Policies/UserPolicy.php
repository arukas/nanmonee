<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewSubscription(User $user): bool
    {
        return ! $user->is_admin;
    }

    public function viewAny(User $user): bool
    {
        return $user->is_admin;
    }

    public function create(User $user): bool
    {
        return $user->is_admin;
    }

    public function update(User $user, User $member): bool
    {
        return $user->is_admin && ! $member->is_admin;
    }
}
