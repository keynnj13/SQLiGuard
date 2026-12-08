<?php

namespace Tests\Feature\Database;

use App\Demonstrations\LabDemoDataResetter;
use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Http\Controllers\Admin\LabDataResetController;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * The audit log on real PostgreSQL: constraints, row locks, savepoints and
 * what other sessions can see. Runs ONLY against the isolated `sqliguard_test`
 * database, never sqliguardDB (see UsesPostgresTestDatabase for how to run it
 * and its safety checks).
 *
 * Only the migrations the audit log needs are run there (no lab schema, no
 * grants, nothing for sqliguard_lab), and each test removes the rows it
 * committed.
 */
#[Group('postgres-test-database')]
class AuditLogPostgresTest extends TestCase
{
    use UsesPostgresTestDatabase;

    private const string RESET_PROBE_TABLE = 'audit_test_reset_probe';

    private const array MIGRATIONS = [
        'database/migrations/0001_01_01_000000_create_users_table.php',
        'database/migrations/2026_11_05_132824_add_role_and_is_active_to_users_table.php',
        'database/migrations/2026_11_24_084855_create_lab_control_settings_table.php',
        'database/migrations/2026_12_08_101449_add_super_administrator_to_users_role.php',
        'database/migrations/2026_12_08_112942_create_audit_logs_table.php',
    ];

    private const string ADMIN_PASSWORD = 'Admin-Lab-Pass-42!';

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
        $database->statement('RESET lock_timeout');
        $database->table('audit_logs')->delete();
        $database->table('lab_control_settings')->updateOrInsert(
            ['id' => 'singleton'],
            ['vulnerable_mode_enabled' => true, 'updated_by_user_id' => null],
        );
        $database->table('users')->delete();
        $database->statement('DROP TABLE IF EXISTS '.self::RESET_PROBE_TABLE);
    }

    private function administrator(string $name = 'Postgres Admin'): User
    {
        return User::factory()->administrator()->create(['name' => $name]);
    }

    /**
     * A stand-in for the lab data resetter that writes a probe table through
     * its own transaction on the `pgsql` connection, like the real one.
     */
    private function probeResetter(bool $failAfterWriting = false, ?int $deleteAccountAfterReset = null): LabDemoDataResetter
    {
        DB::statement('CREATE TABLE IF NOT EXISTS '.self::RESET_PROBE_TABLE.' (id bigserial primary key, note text not null)');

        return new class(DB::connection('pgsql'), $failAfterWriting, $deleteAccountAfterReset) extends LabDemoDataResetter
        {
            /** @var list<int> */
            public array $transactionLevels = [];

            public function __construct(
                private readonly Connection $probeConnection,
                private readonly bool $failAfterWriting,
                private readonly ?int $deleteAccountAfterReset,
            ) {
                parent::__construct($probeConnection);
            }

            public function reset(): void
            {
                $this->probeConnection->transaction(function (): void {
                    $this->transactionLevels[] = $this->probeConnection->transactionLevel();
                    $this->probeConnection->table('audit_test_reset_probe')->insert(['note' => 'written by the reset']);

                    if ($this->failAfterWriting) {
                        throw new RuntimeException(self::FAILURE_MESSAGE);
                    }
                });

                if ($this->deleteAccountAfterReset !== null) {
                    // Makes the audit entry that follows fail (its actor no longer exists).
                    $this->probeConnection->table('users')->where('id', $this->deleteAccountAfterReset)->delete();
                }
            }
        };
    }

    public function test_the_table_has_the_expected_types_constraints_indexes_and_no_lab_access(): void
    {
        $columns = collect(DB::select(
            "select column_name, data_type, is_nullable from information_schema.columns
             where table_schema = 'public' and table_name = 'audit_logs' order by ordinal_position"
        ))->mapWithKeys(fn (object $column): array => [$column->column_name => $column->data_type.($column->is_nullable === 'YES' ? ' null' : '')])->all();

        $this->assertSame([
            'id' => 'bigint',
            'occurred_at' => 'timestamp with time zone',
            'actor_source' => 'character varying',
            'actor_user_id' => 'bigint null',
            'actor_name' => 'character varying null',
            'action' => 'character varying',
            'target_user_id' => 'bigint null',
            'target_name' => 'character varying null',
            'details' => 'jsonb',
        ], $columns);

        $checks = collect(DB::select(
            "select conname from pg_constraint where conrelid = 'public.audit_logs'::regclass and contype = 'c' order by conname"
        ))->pluck('conname')->all();
        $this->assertSame([
            'audit_logs_action_check',
            'audit_logs_actor_matches_source',
            'audit_logs_actor_name_matches_actor',
            'audit_logs_actor_source_check',
            'audit_logs_details_is_object',
            'audit_logs_target_matches_action',
            'audit_logs_target_name_matches_target',
        ], $checks);

        $foreignKeys = collect(DB::select(
            "select conname, confdeltype, confrelid::regclass::text as referenced from pg_constraint
             where conrelid = 'public.audit_logs'::regclass and contype = 'f' order by conname"
        ))->map(fn (object $key): string => "{$key->conname}:{$key->referenced}:{$key->confdeltype}")->all();
        $this->assertSame([
            'audit_logs_actor_user_id_foreign:users:r',
            'audit_logs_target_user_id_foreign:users:r',
        ], $foreignKeys);

        $indexes = collect(DB::select("select indexname from pg_indexes where schemaname = 'public' and tablename = 'audit_logs' order by indexname"))->pluck('indexname')->all();
        $this->assertSame(['audit_logs_actor_user_id_index', 'audit_logs_occurred_at_index', 'audit_logs_pkey', 'audit_logs_target_user_id_index'], $indexes);

        $access = DB::selectOne(
            "select has_table_privilege('sqliguard_lab', 'public.audit_logs', 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER') as lab_table,
                    has_sequence_privilege('sqliguard_lab', 'public.audit_logs_id_seq', 'USAGE, SELECT, UPDATE') as lab_sequence,
                    exists (select 1 from pg_class c cross join lateral aclexplode(c.relacl) a
                            where c.oid in ('public.audit_logs'::regclass, 'public.audit_logs_id_seq'::regclass) and a.grantee = 0) as granted_to_public"
        );
        $this->assertFalse($access->lab_table);
        $this->assertFalse($access->lab_sequence);
        $this->assertFalse($access->granted_to_public);
    }

    /**
     * Rows that break one constraint each, written directly (bypassing the model).
     *
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function inconsistentRows(): array
    {
        return [
            'server command with an actor' => [['actor_source' => 'console', 'actor' => true, 'action' => 'account.created', 'target' => true], '23514', 'audit_logs_actor_matches_source'],
            'web action without an actor' => [['actor_source' => 'web', 'actor' => false, 'action' => 'lab.data_reset'], '23514', 'audit_logs_actor_matches_source'],
            'actor without a name snapshot' => [['actor_source' => 'web', 'actor' => true, 'actor_name' => null, 'action' => 'lab.data_reset'], '23514', 'audit_logs_actor_name_matches_actor'],
            'lab action with a target' => [['actor_source' => 'web', 'actor' => true, 'action' => 'lab.data_reset', 'target' => true], '23514', 'audit_logs_target_matches_action'],
            'account action without a target' => [['actor_source' => 'web', 'actor' => true, 'action' => 'account.updated'], '23514', 'audit_logs_target_matches_action'],
            'target without a name snapshot' => [['actor_source' => 'web', 'actor' => true, 'action' => 'account.updated', 'target' => true, 'target_name' => null], '23514', 'audit_logs_target_name_matches_target'],
            'details as a list' => [['actor_source' => 'web', 'actor' => true, 'action' => 'lab.data_reset', 'details' => '["a"]'], '23514', 'audit_logs_details_is_object'],
            'details as text' => [['actor_source' => 'web', 'actor' => true, 'action' => 'lab.data_reset', 'details' => '"note"'], '23514', 'audit_logs_details_is_object'],
            'unknown action' => [['actor_source' => 'web', 'actor' => true, 'action' => 'account.deleted', 'target' => true], '23514', 'audit_logs_action_check'],
            'unknown source' => [['actor_source' => 'api', 'actor' => true, 'action' => 'lab.data_reset'], '23514', 'audit_logs_actor_source_check'],
            'actor that does not exist' => [['actor_source' => 'web', 'actor' => 'missing', 'action' => 'lab.data_reset'], '23503', 'audit_logs_actor_user_id_foreign'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    #[DataProvider('inconsistentRows')]
    public function test_postgresql_rejects_inconsistent_rows(array $row, string $sqlState, string $constraint): void
    {
        $account = $this->administrator();
        $accountId = $row['actor'] === 'missing' ? $account->id + 1_000_000 : $account->id;
        $values = [
            'actor_source' => $row['actor_source'],
            'actor_user_id' => $row['actor'] ? $accountId : null,
            'actor_name' => array_key_exists('actor_name', $row) ? $row['actor_name'] : ($row['actor'] ? 'Snapshot' : null),
            'action' => $row['action'],
            'target_user_id' => ($row['target'] ?? false) ? $account->id : null,
            'target_name' => array_key_exists('target_name', $row) ? $row['target_name'] : (($row['target'] ?? false) ? 'Snapshot' : null),
            'details' => $row['details'] ?? '{}',
        ];

        try {
            DB::table('audit_logs')->insert($values);
            $this->fail("PostgreSQL accepted a row that breaks {$constraint}.");
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, $exception->getCode());
            $this->assertStringContainsString($constraint, $exception->getMessage());
        }

        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_an_account_named_in_the_audit_log_cannot_be_deleted(): void
    {
        $administrator = $this->administrator();
        DB::transaction(fn () => AuditLog::record(AuditAction::LabDataReset, $administrator, null));

        try {
            DB::table('users')->where('id', $administrator->id)->delete();
            $this->fail('An account named in the audit log was deleted.');
        } catch (QueryException $exception) {
            // ON DELETE RESTRICT reports restrict_violation.
            $this->assertSame('23001', $exception->getCode());
            $this->assertStringContainsString('audit_logs_actor_user_id_foreign', $exception->getMessage());
        }

        $this->assertTrue(DB::table('users')->where('id', $administrator->id)->exists());
    }

    public function test_recording_outside_a_transaction_is_refused_and_writes_nothing(): void
    {
        $administrator = $this->administrator();

        $this->assertSame(0, DB::transactionLevel());
        $this->assertThrows(fn () => AuditLog::record(AuditAction::LabDataReset, $administrator, null), LogicException::class, AuditLog::TRANSACTION_REQUIRED_MESSAGE);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_an_entry_is_invisible_to_other_sessions_until_committed_and_gone_after_rollback(): void
    {
        $administrator = $this->administrator();

        DB::beginTransaction();
        AuditLog::record(AuditAction::LabDataReset, $administrator, null);
        $this->assertSame(1, DB::table('audit_logs')->count(), 'The writing session sees its own entry.');
        $this->assertSame(0, $this->second()->table('audit_logs')->count(), 'Other sessions do not see an uncommitted entry.');
        DB::rollBack();

        $this->assertSame(0, DB::table('audit_logs')->count());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());

        DB::transaction(fn () => AuditLog::record(AuditAction::LabDataReset, $administrator, null));
        $this->assertSame(1, $this->second()->table('audit_logs')->count(), 'A committed entry is visible to other sessions.');
    }

    public function test_a_toggle_waits_for_the_setting_row_lock_and_records_the_committed_previous_value(): void
    {
        $administrator = $this->administrator('Concurrent Admin');

        // Another session changes the setting and holds the row lock.
        $this->second()->beginTransaction();
        $this->second()->table('lab_control_settings')->where('id', 'singleton')->update(['vulnerable_mode_enabled' => false]);

        DB::statement("SET lock_timeout = '500ms'");
        $this->actingAs($administrator)
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '0'])
            ->assertSessionHasErrors(['vulnerable_mode' => 'The Vulnerable Mode setting could not be saved. It has not been changed.']);
        $this->assertSame(0, DB::table('audit_logs')->count(), 'A request that could not take the lock writes no entry.');

        $this->second()->commit();
        DB::statement('RESET lock_timeout');

        // The other session's committed value (disabled) is what this request sees under the lock.
        $this->actingAs($administrator)
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '0'])
            ->assertSessionHas('status', 'Vulnerable Mode setting disabled.');
        $this->assertSame(0, DB::table('audit_logs')->count(), 'No change, so no entry.');

        $this->actingAs($administrator)
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '1'])
            ->assertSessionHas('status', 'Vulnerable Mode setting enabled.');

        $entry = AuditLog::query()->sole();
        $this->assertSame(AuditAction::LabVulnerableModeChanged, $entry->action);
        // jsonb stores object keys in its own order, so compare the content only.
        $this->assertEquals(['from' => false, 'to' => true], $entry->details);
        $this->assertSame('Concurrent Admin', $entry->actor_name);
        $this->assertSame(1, $this->second()->table('audit_logs')->count());
    }

    public function test_a_reset_and_its_audit_entry_commit_together_with_the_reset_as_a_savepoint(): void
    {
        $administrator = $this->administrator();
        $resetter = $this->probeResetter();
        $this->app->instance(LabDemoDataResetter::class, $resetter);

        $this->actingAs($administrator)
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => 'RESET LAB DATA'])
            ->assertSessionHas('status', LabDataResetController::SUCCESS_MESSAGE);

        $this->assertSame([2], $resetter->transactionLevels, "The resetter's transaction ran nested inside the controller's (a savepoint).");
        $this->assertSame(1, $this->second()->table(self::RESET_PROBE_TABLE)->count());
        $this->assertSame(1, $this->second()->table('audit_logs')->where('action', 'lab.data_reset')->count());
    }

    public function test_a_reset_that_fails_inside_its_savepoint_leaves_no_writes_and_no_entry(): void
    {
        $administrator = $this->administrator();
        $this->app->instance(LabDemoDataResetter::class, $this->probeResetter(failAfterWriting: true));

        $this->actingAs($administrator)
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => 'RESET LAB DATA'])
            ->assertSessionHasErrors(['lab_data_reset' => LabDataResetController::FAILURE_MESSAGE]);

        $this->assertSame(0, $this->second()->table(self::RESET_PROBE_TABLE)->count());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_a_completed_reset_is_rolled_back_when_its_audit_entry_fails(): void
    {
        $administrator = $this->administrator();
        $this->app->instance(LabDemoDataResetter::class, $this->probeResetter(deleteAccountAfterReset: $administrator->id));

        $this->actingAs($administrator)
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => 'RESET LAB DATA'])
            ->assertSessionHasErrors(['lab_data_reset' => LabDataResetController::FAILURE_MESSAGE])
            ->assertSessionMissing('status');

        $this->assertSame(0, $this->second()->table(self::RESET_PROBE_TABLE)->count(), "The reset's committed savepoint was rolled back with the outer transaction.");
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
        $this->assertTrue($this->second()->table('users')->where('id', $administrator->id)->exists());
    }

    public function test_a_super_admins_toggle_and_reset_commit_with_entries_naming_the_super_admin(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Postgres Super Admin']);
        $resetter = $this->probeResetter();
        $this->app->instance(LabDemoDataResetter::class, $resetter);

        $this->actingAs($superAdministrator)
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '1'])
            ->assertSessionHas('status', 'Vulnerable Mode setting enabled.');
        $this->assertSame(0, $this->second()->table('audit_logs')->count(), 'Saving the current value writes no entry.');

        $this->actingAs($superAdministrator)
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '0'])
            ->assertSessionHas('status', 'Vulnerable Mode setting disabled.');
        $this->actingAs($superAdministrator)
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => 'RESET LAB DATA'])
            ->assertSessionHas('status', LabDataResetController::SUCCESS_MESSAGE);

        $entries = $this->second()->table('audit_logs')->orderBy('id')->get();
        $this->assertSame(['lab.vulnerable_mode_changed', 'lab.data_reset'], $entries->pluck('action')->all());
        foreach ($entries as $entry) {
            $this->assertSame('web', $entry->actor_source);
            $this->assertSame($superAdministrator->id, (int) $entry->actor_user_id);
            $this->assertSame('Postgres Super Admin', $entry->actor_name);
            $this->assertNull($entry->target_user_id);
        }
        $this->assertEquals(['from' => true, 'to' => false], json_decode($entries[0]->details, true));
        $this->assertSame([], json_decode($entries[1]->details, true));
        $this->assertSame($superAdministrator->id, (int) $this->second()->table('lab_control_settings')->value('updated_by_user_id'));
        $this->assertSame(1, $this->second()->table(self::RESET_PROBE_TABLE)->count());
    }

    public function test_a_super_admins_completed_reset_is_rolled_back_when_its_audit_entry_fails(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $this->app->instance(LabDemoDataResetter::class, $this->probeResetter(deleteAccountAfterReset: $superAdministrator->id));

        $this->actingAs($superAdministrator)
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => 'RESET LAB DATA'])
            ->assertSessionHasErrors(['lab_data_reset' => LabDataResetController::FAILURE_MESSAGE])
            ->assertSessionMissing('status');

        $this->assertSame(0, $this->second()->table(self::RESET_PROBE_TABLE)->count());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
        $this->assertTrue($this->second()->table('users')->where('id', $superAdministrator->id)->exists());
    }

    public function test_create_admin_records_a_console_entry_and_a_unique_email_race_leaves_neither(): void
    {
        $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Console Admin')
            ->expectsQuestion('Email address', 'console.admin@example.test')
            ->expectsQuestion('Password (input is hidden)', self::ADMIN_PASSWORD)
            ->expectsQuestion('Confirm password', self::ADMIN_PASSWORD)
            ->assertSuccessful();

        $entry = AuditLog::query()->sole();
        $this->assertSame(AuditActorSource::Console, $entry->actor_source);
        $this->assertNull($entry->actor_user_id);
        $this->assertSame('Console Admin', $entry->target_name);
        $this->assertSame(['role' => 'administrator'], $entry->details);

        // Another operator commits the same email after this command's
        // uniqueness check passed, from a separate session.
        User::creating(function (User $user): void {
            if ($user->email === 'race@example.test') {
                $this->second()->table('users')->insert([
                    'name' => 'Other Operator',
                    'email' => 'race@example.test',
                    'password' => 'not-a-real-hash',
                    'role' => 'administrator',
                ]);
            }
        });

        $this->artisan('sqliguard:create-admin')
            ->expectsConfirmation('An active administrator already exists. Create another administrator account?', 'yes')
            ->expectsQuestion('Name', 'Racing Admin')
            ->expectsQuestion('Email address', 'race@example.test')
            ->expectsQuestion('Password (input is hidden)', self::ADMIN_PASSWORD)
            ->expectsQuestion('Confirm password', self::ADMIN_PASSWORD)
            ->expectsOutput('An account with this email address already exists. No account was created.')
            ->assertFailed();

        $this->assertSame(1, $this->second()->table('audit_logs')->count(), 'Only the first creation is audited.');
        $this->assertSame(['Other Operator'], $this->second()->table('users')->where('email', 'race@example.test')->pluck('name')->all());
        $this->assertFalse($this->second()->table('users')->where('name', 'Racing Admin')->exists());
    }

    public function test_the_audit_migration_cannot_be_rolled_back_while_entries_exist(): void
    {
        $administrator = $this->administrator();
        DB::transaction(fn () => AuditLog::record(AuditAction::LabDataReset, $administrator, null));

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_08_112942_create_audit_logs_table.php');

        $this->assertThrows(fn () => $migration->down(), RuntimeException::class, 'Rollback refused: the audit log contains entries.');
        $this->assertTrue(Schema::hasTable('audit_logs'));
        $this->assertSame(1, DB::table('audit_logs')->count());

        // An empty table may be dropped. Checked inside a rolled-back
        // transaction so the shared test schema stays in place.
        DB::table('audit_logs')->delete();
        DB::beginTransaction();
        $migration->down();
        $this->assertFalse(Schema::hasTable('audit_logs'));
        DB::rollBack();
        $this->assertTrue(Schema::hasTable('audit_logs'));
    }
}
