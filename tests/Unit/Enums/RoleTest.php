<?php

namespace Tests\Unit\Enums;

use App\Enums\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RoleTest extends TestCase
{
    /**
     * @return array<string, array{string, Role, string, string}>
     */
    public static function roles(): array
    {
        return [
            'super admin' => ['super_administrator', Role::SuperAdministrator, 'Super Admin', 'platform.dashboard'],
            'administrator' => ['administrator', Role::Administrator, 'Administrator', 'admin.dashboard'],
            'student' => ['student', Role::Student, 'Student/Tester', 'student.dashboard'],
        ];
    }

    #[DataProvider('roles')]
    public function test_stored_value_maps_to_its_role_label_and_landing_page(string $value, Role $role, string $label, string $homeRoute): void
    {
        $this->assertSame($role, Role::from($value));
        $this->assertSame($label, $role->label());
        $this->assertSame($homeRoute, $role->homeRoute());
    }

    public function test_only_the_three_approved_roles_exist(): void
    {
        $this->assertSame(
            ['super_administrator', 'administrator', 'student'],
            array_column(Role::cases(), 'value'),
        );
    }
}
