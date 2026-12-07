<?php

namespace App\Policies;

use App\Models\User;

class TelegramSettingPolicy
{
    public function view(User $user): bool
    {
        return $user->is_admin && $user->is_active;
    }

    public function update(User $user): bool
    {
        return $user->is_admin && $user->is_active;
    }
}
