<?php

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

/**
 * Authorization for the administrative audit log: read-only, and readable
 * by Super Admins only. Nobody may create, change or delete an entry through
 * the application; entries are written only by AuditLog::record().
 */
class AuditLogPolicy
{
    /**
     * Determine whether the user can list audit entries.
     */
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdministrator();
    }

    /**
     * Determine whether the user can view an audit entry.
     */
    public function view(User $user, AuditLog $auditLog): bool
    {
        return $user->isSuperAdministrator();
    }

    /**
     * Entries are never created through an authorized user action.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Entries are immutable.
     */
    public function update(User $user, AuditLog $auditLog): bool
    {
        return false;
    }

    /**
     * Entries are never deleted through the application.
     */
    public function delete(User $user, AuditLog $auditLog): bool
    {
        return false;
    }
}
