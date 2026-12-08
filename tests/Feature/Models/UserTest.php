<?php

namespace Tests\Feature\Models;

use App\Enums\Role;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserTest extends TestCase
{
    /**
     * @return array<string, array{Role, list<Role>}>
     */
    public static function assignableRolesByActor(): array
    {
        return [
            'super admin' => [Role::SuperAdministrator, [Role::Administrator, Role::Student]],
            'administrator' => [Role::Administrator, [Role::Student]],
            'student' => [Role::Student, []],
        ];
    }

    #[DataProvider('assignableRolesByActor')]
    public function test_assignable_roles_never_include_super_admin(Role $actorRole, array $expected): void
    {
        $actor = User::factory()->make(['role' => $actorRole]);

        $this->assertSame($expected, $actor->assignableRoles());
        $this->assertNotContains(Role::SuperAdministrator, $actor->assignableRoles());
    }

    public function test_super_admin_is_neither_an_administrator_nor_a_student(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->make();

        $this->assertTrue($superAdministrator->isSuperAdministrator());
        $this->assertFalse($superAdministrator->isAdministrator());
        $this->assertFalse($superAdministrator->hasRole(Role::Student));
    }

    public function test_super_admin_role_cannot_be_mass_assigned(): void
    {
        $user = new User(['name' => 'Mass Assigned', 'role' => Role::SuperAdministrator->value]);

        $this->assertSame(Role::Student, $user->role);
    }
}
