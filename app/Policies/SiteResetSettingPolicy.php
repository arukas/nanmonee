<?php

namespace App\Policies;

use App\Models\User;

class SiteResetSettingPolicy
{
    public function update(User $user): bool
    {
        return $user->is_admin;
    }
}
