<?php

namespace Tests\Feature\Policies;

use App\Enums\Role;
use App\Models\LabControlSetting;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LabControlSettingPolicyTest extends TestCase
{
    /**
     * @return array<string, array{Role, bool}>
     */
    public static function roles(): array
    {
        return [
            'super admin is allowed' => [Role::SuperAdministrator, true],
            'administrator is allowed' => [Role::Administrator, true],
            'student is denied' => [Role::Student, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_only_super_admins_and_administrators_can_view_or_change_the_lab_controls(Role $role, bool $allowed): void
    {
        $user = User::factory()->make(['role' => $role]);

        $this->assertSame($allowed, $user->can('view', LabControlSetting::class));
        $this->assertSame($allowed, $user->can('update', LabControlSetting::class));
        $this->assertSame($allowed, $user->can('resetLabData', LabControlSetting::class));
    }
}
