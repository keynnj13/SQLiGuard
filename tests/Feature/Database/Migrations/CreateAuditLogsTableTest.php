<?php

namespace Tests\Feature\Database\Migrations;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The create_audit_logs_table migration, run up and down on the in-memory
 * SQLite test database. Its PostgreSQL constraints are covered by
 * AuditLogPostgresTest on the isolated sqliguard_test database.
 */
class CreateAuditLogsTableTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MIGRATION = '2026_12_08_112942_create_audit_logs_table.php';

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    public function test_an_empty_audit_log_can_be_rolled_back_and_recreated(): void
    {
        User::factory()->administrator()->create();

        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('audit_logs'));

        $this->migration()->up();
        $this->assertSame(
            ['id', 'occurred_at', 'actor_source', 'actor_user_id', 'actor_name', 'action', 'target_user_id', 'target_name', 'details'],
            Schema::getColumnListing('audit_logs'),
        );
    }

    public function test_rollback_is_refused_while_the_audit_log_has_entries_and_changes_nothing(): void
    {
        $administrator = User::factory()->administrator()->create();
        DB::transaction(fn () => AuditLog::record(AuditAction::LabDataReset, $administrator, null));
        $before = DB::table('audit_logs')->get();

        $this->assertThrows(
            fn () => $this->migration()->down(),
            RuntimeException::class,
            'Rollback refused: the audit log contains entries. The audit trail is never dropped by a migration.',
        );

        $this->assertTrue(Schema::hasTable('audit_logs'));
        $this->assertEquals($before, DB::table('audit_logs')->get());
    }

    public function test_the_database_rejects_an_action_outside_the_fixed_list(): void
    {
        $this->assertThrows(fn () => DB::table('audit_logs')->insert([
            'actor_source' => 'console',
            'action' => 'account.deleted',
            'details' => '{}',
        ]), QueryException::class);

        $this->assertThrows(fn () => DB::table('audit_logs')->insert([
            'actor_source' => 'browser',
            'action' => 'lab.data_reset',
            'details' => '{}',
        ]), QueryException::class);
    }
}
