<?php

namespace Tests\Feature\Policies;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditLogPolicyTest extends TestCase
{
    /**
     * @return array<string, array{Role, bool}>
     */
    public static function roles(): array
    {
        return [
            'super admin may read' => [Role::SuperAdministrator, true],
            'administrator is denied' => [Role::Administrator, false],
            'student is denied' => [Role::Student, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_only_super_admins_can_read_the_audit_log_and_nobody_can_write_it(Role $role, bool $canRead): void
    {
        $user = User::factory()->make(['role' => $role]);
        $entry = new AuditLog;

        $this->assertSame([
            'viewAny' => $canRead,
            'view' => $canRead,
            'create' => false,
            'update' => false,
            'delete' => false,
        ], [
            'viewAny' => $user->can('viewAny', AuditLog::class),
            'view' => $user->can('view', $entry),
            'create' => $user->can('create', AuditLog::class),
            'update' => $user->can('update', $entry),
            'delete' => $user->can('delete', $entry),
        ]);
    }

    public function test_abilities_the_policy_does_not_define_are_denied(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->make();

        $this->assertFalse($superAdministrator->can('restore', new AuditLog));
        $this->assertFalse($superAdministrator->can('forceDelete', new AuditLog));
    }
}
