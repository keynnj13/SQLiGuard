<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allows the `super_administrator` role in `users.role`.
 *
 * Only the role check constraint changes: no account is updated, promoted or
 * demoted, and the column default stays `student`. Role values are listed
 * literally (not read from App\Enums\Role) so this migration keeps its
 * meaning if the enum changes later.
 *
 * PostgreSQL: the `users_role_check` constraint created by the
 * add_role_and_is_active_to_users_table migration is replaced in place.
 * SQLite (the test database): the column is rebuilt with the new check.
 *
 * Rolling back is refused while any Super Admin account exists, because
 * restoring the old constraint would require demoting or deleting those
 * accounts. That decision is never made silently by a migration.
 */
return new class extends Migration
{
    public const string ROLLBACK_REFUSED_MESSAGE = 'Rollback refused: Super Admin accounts exist. '
        .'Change the role of those accounts deliberately before rolling back this migration.';

    /**
     * Roles allowed after this migration.
     */
    private const array ROLES = ['super_administrator', 'administrator', 'student'];

    /**
     * Roles allowed before this migration.
     */
    private const array PREVIOUS_ROLES = ['administrator', 'student'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->allowRoles(self::ROLES);
    }

    /**
     * Reverse the migrations.
     *
     * On PostgreSQL, a Super Admin inserted between the check below and the
     * constraint change makes ADD CONSTRAINT fail (PostgreSQL validates every
     * existing row), so the rollback still fails safely and changes nothing.
     */
    public function down(): void
    {
        if (DB::table('users')->where('role', 'super_administrator')->exists()) {
            throw new RuntimeException(self::ROLLBACK_REFUSED_MESSAGE);
        }

        $this->allowRoles(self::PREVIOUS_ROLES);
    }

    /**
     * Replace the role check constraint so that it allows exactly these roles.
     *
     * @param  list<string>  $roles
     */
    private function allowRoles(array $roles): void
    {
        match (DB::getDriverName()) {
            'pgsql' => DB::statement(sprintf(
                'ALTER TABLE users DROP CONSTRAINT users_role_check, ADD CONSTRAINT users_role_check CHECK (role IN (%s))',
                implode(', ', array_map(fn (string $role): string => "'{$role}'", $roles)),
            )),
            'sqlite' => Schema::table('users', function (Blueprint $table) use ($roles): void {
                $table->enum('role', $roles)->default('student')->change();
            }),
            default => throw new RuntimeException('The users role constraint can only be changed on PostgreSQL or SQLite.'),
        };
    }
};
