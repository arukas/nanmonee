<?php

namespace App\Policies;

use App\Models\AccessGroup;
use App\Models\User;

class AccessGroupPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_admin;
    }

    public function create(User $user): bool
    {
        return $user->is_admin;
    }

    public function update(User $user, AccessGroup $accessGroup): bool
    {
        return $user->is_admin;
    }
}
