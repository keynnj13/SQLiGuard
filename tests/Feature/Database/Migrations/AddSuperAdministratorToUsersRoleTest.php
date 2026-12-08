<?php

namespace Tests\Feature\Database\Migrations;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The migration that allows `super_administrator` in `users.role`, run up and
 * down on the in-memory SQLite test database. Its PostgreSQL branch is not
 * exercised here: tests never connect to the application database.
 */
class AddSuperAdministratorToUsersRoleTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MIGRATION = '2026_12_08_101449_add_super_administrator_to_users_role.php';

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function insertUserWithRole(string $role): void
    {
        DB::table('users')->insert([
            'name' => 'Constraint Probe',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'not-a-real-hash',
            'role' => $role,
        ]);
    }

    public function test_after_migrating_the_database_accepts_super_admin_and_still_rejects_unknown_roles(): void
    {
        $this->insertUserWithRole('super_administrator');

        $this->assertDatabaseHas('users', ['role' => 'super_administrator']);
        $this->assertThrows(fn () => $this->insertUserWithRole('superuser'), QueryException::class);
    }

    public function test_rollback_without_super_admins_restores_the_two_role_constraint_and_keeps_accounts(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->inactive()->create();

        $this->migration()->down();

        $this->assertThrows(fn () => $this->insertUserWithRole('super_administrator'), QueryException::class);
        $this->insertUserWithRole('administrator');
        $this->assertSame(Role::Administrator, $administrator->refresh()->role);
        $this->assertTrue($administrator->is_active);
        $this->assertSame(Role::Student, $student->refresh()->role);
        $this->assertFalse($student->is_active);

        $this->migration()->up();

        $this->insertUserWithRole('super_administrator');
        $this->assertDatabaseCount('users', 4);
        $this->assertSame(Role::Administrator, $administrator->refresh()->role);
    }

    public function test_rollback_is_refused_while_a_super_admin_exists_and_changes_nothing(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $administrator = User::factory()->administrator()->create();

        $this->assertThrows(
            fn () => $this->migration()->down(),
            RuntimeException::class,
            'Rollback refused: Super Admin accounts exist. Change the role of those accounts deliberately before rolling back this migration.',
        );

        $this->assertDatabaseCount('users', 2);
        $this->assertSame(Role::SuperAdministrator, $superAdministrator->refresh()->role);
        $this->assertTrue($superAdministrator->is_active);
        $this->assertSame(Role::Administrator, $administrator->refresh()->role);
        $this->insertUserWithRole('super_administrator');
        $this->assertSame(2, User::query()->where('role', Role::SuperAdministrator)->count());
    }
}
