<?php

namespace Tests\Feature\Policies;

use App\Enums\Role;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserPolicyTest extends TestCase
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
    public function test_listing_and_creating_accounts_follow_the_role(Role $role, bool $allowed): void
    {
        $actor = User::factory()->make(['role' => $role]);

        $this->assertSame($allowed, $actor->can('viewAny', User::class));
        $this->assertSame($allowed, $actor->can('create', User::class));
    }

    /**
     * Abilities on another account, by actor and target role:
     * [update (details and password), changeRole, changeStatus].
     *
     * @return array<string, array{Role, Role, array{bool, bool, bool}}>
     */
    public static function otherAccounts(): array
    {
        return [
            'super admin on another super admin' => [Role::SuperAdministrator, Role::SuperAdministrator, [false, false, true]],
            'super admin on an administrator' => [Role::SuperAdministrator, Role::Administrator, [true, true, true]],
            'super admin on a student' => [Role::SuperAdministrator, Role::Student, [true, true, true]],
            'administrator on a super admin' => [Role::Administrator, Role::SuperAdministrator, [false, false, false]],
            'administrator on another administrator' => [Role::Administrator, Role::Administrator, [false, false, false]],
            'administrator on a student' => [Role::Administrator, Role::Student, [true, false, true]],
            'student on a super admin' => [Role::Student, Role::SuperAdministrator, [false, false, false]],
            'student on an administrator' => [Role::Student, Role::Administrator, [false, false, false]],
            'student on another student' => [Role::Student, Role::Student, [false, false, false]],
        ];
    }

    /**
     * @param  array{bool, bool, bool}  $allowed
     */
    #[DataProvider('otherAccounts')]
    public function test_abilities_on_another_account_follow_the_actor_and_target_roles(Role $actorRole, Role $targetRole, array $allowed): void
    {
        $actor = User::factory()->make(['id' => 1, 'role' => $actorRole]);
        $target = User::factory()->make(['id' => 2, 'role' => $targetRole]);

        $this->assertSame($allowed, [
            $actor->can('update', $target),
            $actor->can('changeRole', $target),
            $actor->can('changeStatus', $target),
        ]);
    }

    /**
     * Abilities on one's own account: [update, changeRole, changeStatus].
     * changeStatus is allowed so that the controller refuses
     * self-deactivation with its own message.
     *
     * @return array<string, array{Role, array{bool, bool, bool}}>
     */
    public static function ownAccounts(): array
    {
        return [
            'super admin' => [Role::SuperAdministrator, [true, false, true]],
            'administrator' => [Role::Administrator, [true, false, true]],
            'student' => [Role::Student, [false, false, false]],
        ];
    }

    /**
     * @param  array{bool, bool, bool}  $allowed
     */
    #[DataProvider('ownAccounts')]
    public function test_abilities_on_your_own_account_follow_the_role(Role $role, array $allowed): void
    {
        $actor = User::factory()->make(['id' => 1, 'role' => $role]);

        $this->assertSame($allowed, [
            $actor->can('update', $actor),
            $actor->can('changeRole', $actor),
            $actor->can('changeStatus', $actor),
        ]);
    }

    public function test_two_unsaved_accounts_are_not_treated_as_the_same_account(): void
    {
        $administrator = User::factory()->make(['role' => Role::Administrator]);
        $otherAdministrator = User::factory()->make(['role' => Role::Administrator]);

        $this->assertFalse($administrator->can('update', $otherAdministrator));
        $this->assertFalse($administrator->can('changeStatus', $otherAdministrator));
    }
}
