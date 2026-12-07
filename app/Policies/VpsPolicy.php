<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Vps;

class VpsPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_admin;
    }

    public function create(User $user): bool
    {
        return $user->is_admin;
    }

    public function view(User $user, Vps $vps): bool
    {
        return $user->is_admin;
    }

    public function update(User $user, Vps $vps): bool
    {
        return $user->is_admin;
    }
}
