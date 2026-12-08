<?php

namespace App\Enums;

/**
 * The application roles. The string values are stored in `users.role` and
 * used as `role:` middleware parameters; keep them in sync with the check
 * constraint in the add_super_administrator_to_users_role migration.
 *
 * SuperAdministrator is never assignable through the web interface (see
 * User::assignableRoles()). It is granted no permission by default: every
 * policy and route group grants each role explicitly.
 */
enum Role: string
{
    case SuperAdministrator = 'super_administrator';
    case Administrator = 'administrator';
    case Student = 'student';

    /**
     * Human-readable name shown in the interface.
     */
    public function label(): string
    {
        return match ($this) {
            self::SuperAdministrator => 'Super Admin',
            self::Administrator => 'Administrator',
            self::Student => 'Student/Tester',
        };
    }

    /**
     * Name of the route a user with this role lands on after logging in.
     */
    public function homeRoute(): string
    {
        return match ($this) {
            self::SuperAdministrator => 'platform.dashboard',
            self::Administrator => 'admin.dashboard',
            self::Student => 'student.dashboard',
        };
    }
}
