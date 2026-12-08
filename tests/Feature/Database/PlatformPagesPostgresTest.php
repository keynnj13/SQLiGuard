<?php

namespace Tests\Feature\Database;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The Super Admin platform queries on real PostgreSQL (`sqliguard_test` only,
 * through UsesPostgresTestDatabase): the audit log list with its jsonb details
 * and timestamptz ordering, and the grouped account counts with boolean
 * statuses. Uses the same migrations as the other audit tests; the dashboard
 * page itself needs the comparison tables and is covered on SQLite.
 */
#[Group('postgres-test-database')]
class PlatformPagesPostgresTest extends TestCase
{
    use UsesPostgresTestDatabase;

    private const array MIGRATIONS = [
        'database/migrations/0001_01_01_000000_create_users_table.php',
        'database/migrations/2026_11_05_132824_add_role_and_is_active_to_users_table.php',
        'database/migrations/2026_11_24_084855_create_lab_control_settings_table.php',
        'database/migrations/2026_12_08_101449_add_super_administrator_to_users_role.php',
        'database/migrations/2026_12_08_112942_create_audit_logs_table.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->connectToPostgresTestDatabase(self::MIGRATIONS);
    }

    protected function tearDown(): void
    {
        $this->disconnectFromPostgresTestDatabase();

        parent::tearDown();
    }

    /**
     * Remove what the tests committed, through the query builder (the
     * AuditLog model refuses deletes). Only ever runs on sqliguard_test.
     */
    private function removeCommittedRows(): void
    {
        $database = DB::connection('pgsql');
        $database->table('audit_logs')->delete();
        $database->table('lab_control_settings')->updateOrInsert(
            ['id' => 'singleton'],
            ['vulnerable_mode_enabled' => true, 'updated_by_user_id' => null],
        );
        $database->table('users')->delete();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(AuditAction $action, ?User $actor, ?User $target, array $details = []): AuditLog
    {
        return DB::transaction(fn (): AuditLog => AuditLog::record($action, $actor, $target, $details));
    }

    public function test_the_audit_log_lists_postgresql_entries_newest_first_with_decoded_details(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Postgres Owner', 'email' => 'postgres.owner@example.test']);
        $student = User::factory()->create(['name' => 'Postgres Student']);

        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC'));
        $oldest = $this->record(AuditAction::SuperAdminCreated, null, $superAdministrator, ['initial' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'));
        // Recorded at the same moment: the higher ID is listed first.
        $roleChange = $this->record(AuditAction::AccountRoleChanged, $superAdministrator, $student, ['to_role' => 'administrator', 'from_role' => 'student']);
        $toggle = $this->record(AuditAction::LabVulnerableModeChanged, $superAdministrator, null, ['from' => true, 'to' => false]);
        $this->travelBack();
        $student->forceFill(['name' => 'Renamed Student'])->save();

        $response = $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))->assertOk();

        $this->assertSame([$toggle->id, $roleChange->id, $oldest->id], $response->viewData('entries')->pluck('id')->all());
        $response->assertSeeInOrder([
            'Vulnerable Mode setting changed', 'Previous setting:', 'Enabled', 'New setting:', 'Disabled',
            'Account role changed', 'Postgres Student', 'Previous role:', 'Student/Tester', 'New role:', 'Administrator',
            'Server command', 'Super Admin account created', 'First Super Admin account:', 'Yes',
        ])
            ->assertDontSee('Renamed Student')
            ->assertDontSee('postgres.owner@example.test')
            ->assertDontSee('from_role');
    }

    public function test_the_account_counts_are_grouped_by_role_and_boolean_status_on_postgresql(): void
    {
        User::factory()->superAdministrator()->create();
        User::factory()->superAdministrator()->inactive()->create();
        User::factory()->administrator()->count(2)->create();
        User::factory()->count(3)->create();
        User::factory()->inactive()->create();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $counts = User::countsByRoleAndStatus();
        DB::disableQueryLog();

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(
            [
                ['role' => Role::SuperAdministrator, 'active' => 1, 'inactive' => 1, 'total' => 2],
                ['role' => Role::Administrator, 'active' => 2, 'inactive' => 0, 'total' => 2],
                ['role' => Role::Student, 'active' => 3, 'inactive' => 1, 'total' => 4],
            ],
            $counts['roles'],
        );
        $this->assertSame([6, 2, 8], [$counts['active'], $counts['inactive'], $counts['total']]);
        $this->assertSame(8, (int) $this->second()->table('users')->count());
    }
}
