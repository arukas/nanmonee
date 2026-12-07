<?php

namespace App\Policies;

use App\Models\Certificate;
use App\Models\User;

class CertificatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_admin;
    }

    public function create(User $user): bool
    {
        return $user->is_admin;
    }

    public function update(User $user, Certificate $certificate): bool
    {
        return $user->is_admin;
    }

    public function delete(User $user, Certificate $certificate): bool
    {
        return $user->is_admin;
    }
}
