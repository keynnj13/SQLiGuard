<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Authorization for the Lab Controls (Vulnerable Mode setting and the lab
 * data reset). Only Super Admins and Administrators may view or use them; the
 * routes are also in the `role:super_administrator,administrator` group.
 * Every real change is audited with the acting account.
 */
class LabControlSettingPolicy
{
    /**
     * Determine whether the user can view the lab controls.
     */
    public function view(User $user): bool
    {
        return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
    }

    /**
     * Determine whether the user can change the lab controls.
     */
    public function update(User $user): bool
    {
        return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
    }

    /**
     * Determine whether the user can reset the fictitious lab demonstration data.
     */
    public function resetLabData(User $user): bool
    {
        return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
    }
}
