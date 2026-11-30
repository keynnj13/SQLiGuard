<?php

namespace App\Policies;

use App\Models\User;

/**
 * Authorization for the administrator Lab Controls (Vulnerable Mode setting
 * and the lab data reset). Only administrators may view or use them; the
 * routes are also in the `role:administrator` group.
 */
class LabControlSettingPolicy
{
    /**
     * Determine whether the user can view the lab controls.
     */
    public function view(User $user): bool
    {
        return $user->isAdministrator();
    }

    /**
     * Determine whether the user can change the lab controls.
     */
    public function update(User $user): bool
    {
        return $user->isAdministrator();
    }

    /**
     * Determine whether the user can reset the fictitious lab demonstration data.
     */
    public function resetLabData(User $user): bool
    {
        return $user->isAdministrator();
    }
}
