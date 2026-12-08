<?php

namespace Tests\Feature\Database;

use App\Console\Commands\CreateSuperAdministrator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * sqliguard:create-super-admin on real PostgreSQL: the advisory lock that
 * serializes provisioning, the check repeated under it, the unique email
 * index and the account and audit entry committing together, as seen from a
 * second session. Runs ONLY against the isolated `sqliguard_test` database,
 * never sqliguardDB (see UsesPostgresTestDatabase).
 */
#[Group('postgres-test-database')]
class SuperAdministratorProvisioningPostgresTest extends TestCase
{
    use UsesPostgresTestDatabase;

    private const array MIGRATIONS = [
        'database/migrations/0001_01_01_000000_create_users_table.php',
        'database/migrations/2026_11_05_132824_add_role_and_is_active_to_users_table.php',
        'database/migrations/2026_12_08_101449_add_super_administrator_to_users_role.php',
        'database/migrations/2026_12_08_112942_create_audit_logs_table.php',
    ];

    private const string COMMAND = 'sqliguard:create-super-admin';

    private const string PASSWORD = 'Super-Lab-Pass-42!';

    private const string INITIAL_NOTICE = 'No Super Admin account exists yet. This creates the initial Super Admin account.';

    private const string CONFIRM_ADDITIONAL = 'Create an additional Super Admin account?';

    private const string CHANGE_IN_PROGRESS = 'Another account change is in progress. No account was created. Run the command again when it has finished.';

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
        $database->table('users')->delete();
    }

    private function createSuperAdministrator(string $email = 'grace@example.test'): PendingCommand
    {
        return $this->artisan(self::COMMAND)
            ->expectsQuestion('Name', 'Grace Owner')
            ->expectsQuestion('Email address', $email)
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD);
    }

    /**
     * Inserts and commits an account through the second session.
     */
    private function insertThroughSecondSession(string $name, string $email, string $role): void
    {
        $this->second()->table('users')->insert([
            'name' => $name,
            'email' => $email,
            'password' => 'not-a-real-hash',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    /**
     * Runs $change once, right after the command's email uniqueness check:
     * after its initial/additional decision and before its transaction.
     */
    private function afterTheEmailCheck(callable $change): void
    {
        $changed = false;

        DB::listen(function (QueryExecuted $query) use ($change, &$changed): void {
            if (! $changed && $query->connectionName === 'pgsql'
                && str_starts_with($query->sql, 'select count(*)') && str_contains($query->sql, 'from "users" where "email" = ?')) {
                $changed = true;
                $change();
            }
        });
    }

    public function test_the_initial_super_admin_and_its_entry_are_committed_together(): void
    {
        $this->createSuperAdministrator()
            ->expectsOutput(self::INITIAL_NOTICE)
            ->expectsOutput('Super Admin account created for grace@example.test.')
            ->assertSuccessful();

        $account = $this->second()->table('users')->where('email', 'grace@example.test')->sole();
        $this->assertSame('super_administrator', $account->role);
        $this->assertTrue($account->is_active);
        $this->assertStringStartsWith('$2y$', $account->password);

        $entry = $this->second()->table('audit_logs')->sole();
        $this->assertSame('super_admin.created', $entry->action);
        $this->assertSame('console', $entry->actor_source);
        $this->assertNull($entry->actor_user_id);
        $this->assertSame($account->id, $entry->target_user_id);
        $this->assertSame('Grace Owner', $entry->target_name);
        $this->assertEquals(['initial' => true], json_decode($entry->details, true));

        foreach (['grace@example.test', self::PASSWORD, $account->password] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, json_encode($entry));
        }
    }

    public function test_an_additional_super_admin_is_recorded_as_not_initial(): void
    {
        $this->insertThroughSecondSession('First Owner', 'first@example.test', 'super_administrator');

        $this->artisan(self::COMMAND)
            ->expectsOutput('A Super Admin account already exists.')
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'yes')
            ->expectsQuestion('Name', 'Backup Owner')
            ->expectsQuestion('Email address', 'backup@example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertSuccessful();

        $this->assertSame(2, $this->second()->table('users')->where('role', 'super_administrator')->count());
        $entry = $this->second()->table('audit_logs')->sole();
        $this->assertSame('Backup Owner', $entry->target_name);
        $this->assertEquals(['initial' => false], json_decode($entry->details, true));
    }

    public function test_a_run_waits_for_a_provisioning_in_progress_and_creates_nothing_while_it_holds_the_lock(): void
    {
        // Another run holds the provisioning lock and has created, but not
        // yet committed, the initial Super Admin. Without the lock this run
        // would not see that row and would create a second "initial" one.
        $this->second()->beginTransaction();
        $this->second()->select('select pg_advisory_xact_lock(?)', [CreateSuperAdministrator::PROVISIONING_LOCK_KEY]);
        $this->insertThroughSecondSession('Other Operator', 'other@example.test', 'super_administrator');

        DB::statement("SET lock_timeout = '500ms'");
        $this->createSuperAdministrator()
            ->expectsOutput(self::INITIAL_NOTICE)
            ->expectsOutput(self::CHANGE_IN_PROGRESS)
            ->assertFailed();

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('audit_logs')->count());

        $this->second()->commit();
        DB::statement('RESET lock_timeout');

        $this->artisan(self::COMMAND)
            ->expectsOutput('A Super Admin account already exists.')
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'no')
            ->expectsOutput('No account was created.')
            ->assertSuccessful();

        $this->assertSame(['Other Operator'], DB::table('users')->pluck('name')->all());
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_an_initial_decision_overtaken_by_a_committed_super_admin_creates_nothing(): void
    {
        $this->afterTheEmailCheck(fn () => $this->insertThroughSecondSession('Other Operator', 'other@example.test', 'super_administrator'));

        $this->createSuperAdministrator()
            ->expectsOutput(self::INITIAL_NOTICE)
            ->expectsOutput('The Super Admin accounts changed while this command was running. No account was created. Run the command again.')
            ->assertFailed();

        $this->assertSame(['Other Operator'], $this->second()->table('users')->pluck('name')->all());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_an_email_committed_by_another_session_after_validation_leaves_no_account_and_no_entry(): void
    {
        Exceptions::fake();
        $this->afterTheEmailCheck(fn () => $this->insertThroughSecondSession('Other Operator', 'race@example.test', 'student'));

        $this->createSuperAdministrator('race@example.test')
            ->expectsOutput('An account with this email address already exists. No account was created.')
            ->doesntExpectOutputToContain('$2y$')
            ->assertFailed();

        $this->assertSame(['Other Operator'], $this->second()->table('users')->pluck('name')->all());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
        Exceptions::assertNothingReported();
    }

    public function test_a_failure_saving_the_account_shows_a_fixed_message_without_the_hash(): void
    {
        Exceptions::fake();
        $this->second()->beginTransaction();
        $this->second()->statement('LOCK TABLE users IN SHARE MODE');

        DB::statement("SET lock_timeout = '500ms'");
        $this->createSuperAdministrator()
            ->expectsOutput(self::CHANGE_IN_PROGRESS)
            ->doesntExpectOutputToContain('insert into')
            ->doesntExpectOutputToContain('$2y$')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertFailed();

        $this->second()->commit();
        $this->assertSame(0, $this->second()->table('users')->count());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
        Exceptions::assertNothingReported();
    }

    public function test_when_the_audit_entry_cannot_be_written_the_saved_account_is_rolled_back(): void
    {
        $this->second()->beginTransaction();
        $this->second()->statement('LOCK TABLE audit_logs IN SHARE MODE');

        DB::statement("SET lock_timeout = '500ms'");
        $this->createSuperAdministrator()
            ->expectsOutput(self::CHANGE_IN_PROGRESS)
            ->assertFailed();

        $this->assertSame(0, $this->second()->table('users')->count(), 'The account saved before the audit entry was rolled back.');
        $this->second()->commit();
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
        $this->assertSame(0, DB::table('users')->count());
    }
}
