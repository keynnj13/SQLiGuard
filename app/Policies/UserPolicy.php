<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Authorization for account management. Every permission is granted
 * explicitly per role; there is no Gate::before.
 *
 * - Super Admins manage Administrator and Student accounts, their own
 *   details, and the status (never the details or role) of other Super Admins.
 * - Administrators manage Student accounts and their own details.
 * - Students manage no accounts.
 *
 * The Super Admin role is never assigned through the web (see
 * User::assignableRoles()). Integrity rules that depend on application state
 * (no self role change, no self deactivation, at least one active
 * Administrator and one active Super Admin) are enforced inside the
 * controller's database transaction, where they can be checked atomically.
 */
class UserPolicy
{
    /**
     * Determine whether the user can view the account list.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
    }

    /**
     * Determine whether the user can create accounts. Which roles they may
     * create is limited by User::assignableRoles().
     */
    public function create(User $user): bool
    {
        return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
    }

    /**
     * Determine whether the user can edit the account's name, email and
     * password: their own account, or an account their role manages.
     */
    public function update(User $user, User $model): bool
    {
        if ($this->isOwnAccount($user, $model)) {
            return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
        }

        return match ($user->role) {
            Role::SuperAdministrator => $model->hasRole(Role::Administrator, Role::Student),
            Role::Administrator => $model->hasRole(Role::Student),
            Role::Student => false,
        };
    }

    /**
     * Determine whether the user can change the account's role. Only Super
     * Admins re-role accounts, never their own and never a Super Admin's.
     */
    public function changeRole(User $user, User $model): bool
    {
        return $user->isSuperAdministrator()
            && ! $this->isOwnAccount($user, $model)
            && $model->hasRole(Role::Administrator, Role::Student);
    }

    /**
     * Determine whether the user can activate or deactivate the account.
     *
     * Super Admins may change the status of any other account, other Super
     * Admins included; Administrators only that of Student accounts. Their
     * own account is allowed here so that the controller can refuse
     * self-deactivation with its own message.
     */
    public function changeStatus(User $user, User $model): bool
    {
        if ($this->isOwnAccount($user, $model)) {
            return $user->hasRole(Role::SuperAdministrator, Role::Administrator);
        }

        return match ($user->role) {
            Role::SuperAdministrator => true,
            Role::Administrator => $model->hasRole(Role::Student),
            Role::Student => false,
        };
    }

    /**
     * Whether both are the same saved account. Two unsaved models both have
     * no key, which Model::is() would treat as the same account.
     */
    private function isOwnAccount(User $user, User $model): bool
    {
        return $user->getKey() !== null && $user->is($model);
    }
}
