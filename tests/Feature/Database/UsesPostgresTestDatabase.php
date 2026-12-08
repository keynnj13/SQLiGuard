<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Connects a test to the isolated `sqliguard_test` PostgreSQL database, never
 * sqliguardDB. Tests using it are skipped unless the environment variable
 * SQLIGUARD_PGSQL_TEST_PASSWORD_FILE names the file holding the password of
 * the `sqliguard_test` role:
 *
 *   SQLIGUARD_PGSQL_TEST_PASSWORD_FILE=<path> php artisan test --group=postgres-test-database
 *
 * Safety:
 * - Host, port, database and user are constants here, not configuration;
 *   only the password is read from the file.
 * - The `pgsql` connection and a second session are replaced by that
 *   connection and `lab` is removed. The test stops unless PostgreSQL itself
 *   reports database and user `sqliguard_test` on both sessions, and refuses
 *   the main sqliguardDB database by name.
 * - Only the migrations the test names are run there, and the test removes
 *   the rows it committed (removeCommittedRows()) before and after it runs.
 *   sqliguard_test has no privileges in sqliguardDB.
 */
trait UsesPostgresTestDatabase
{
    private const string PASSWORD_FILE_VARIABLE = 'SQLIGUARD_PGSQL_TEST_PASSWORD_FILE';

    private const string TEST_DATABASE = 'sqliguard_test';

    private const string TEST_USERNAME = 'sqliguard_test';

    private const string MAIN_DATABASE = 'sqliguardDB';

    private const string SECOND_SESSION = 'sqliguard_test_second_session';

    private bool $connectedToTestDatabase = false;

    /**
     * Remove everything the test committed. Runs only after the identity of
     * both sessions has been checked.
     */
    abstract private function removeCommittedRows(): void;

    /**
     * Call from setUp() after parent::setUp().
     *
     * @param  list<string>  $migrations
     */
    private function connectToPostgresTestDatabase(array $migrations): void
    {
        $passwordFile = getenv(self::PASSWORD_FILE_VARIABLE);

        if (! is_string($passwordFile) || $passwordFile === '') {
            $this->markTestSkipped('Set '.self::PASSWORD_FILE_VARIABLE.' to run the PostgreSQL tests against sqliguard_test.');
        }

        $password = is_readable($passwordFile) ? trim((string) file_get_contents($passwordFile)) : '';

        if ($password === '') {
            $this->fail('The sqliguard_test password file is missing or empty.');
        }

        $connection = [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '5432',
            'database' => self::TEST_DATABASE,
            'username' => self::TEST_USERNAME,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];

        config([
            'database.connections.pgsql' => $connection,
            'database.connections.'.self::SECOND_SESSION => $connection,
            'database.connections.lab' => null,
            'database.default' => 'pgsql',
        ]);
        DB::purge('pgsql');
        DB::purge('lab');
        DB::purge(self::SECOND_SESSION);

        try {
            foreach (['pgsql', self::SECOND_SESSION] as $name) {
                $identity = DB::connection($name)->selectOne('select current_database() as database, current_user as username');

                self::refuseUnlessTestDatabase($name, $identity->database, $identity->username);
            }
        } catch (RuntimeException $refusal) {
            DB::disconnect('pgsql');
            DB::disconnect(self::SECOND_SESSION);

            throw $refusal;
        }

        $this->connectedToTestDatabase = true;
        $this->withoutVite();

        Artisan::call('migrate', ['--path' => $migrations, '--force' => true]);
        $this->removeCommittedRows();
    }

    /**
     * Call from tearDown() before parent::tearDown().
     */
    private function disconnectFromPostgresTestDatabase(): void
    {
        if (! $this->connectedToTestDatabase) {
            return;
        }

        foreach (['pgsql', self::SECOND_SESSION] as $name) {
            while (DB::connection($name)->transactionLevel() > 0) {
                DB::connection($name)->rollBack();
            }
        }

        $this->removeCommittedRows();

        // The role allows only a few connections: close both sessions now
        // instead of waiting for the application to be garbage collected.
        DB::disconnect('pgsql');
        DB::disconnect(self::SECOND_SESSION);
    }

    /**
     * Throws unless PostgreSQL reports the isolated test database and role.
     * The main database is refused by name, whatever the role.
     */
    private static function refuseUnlessTestDatabase(string $session, string $database, string $username): void
    {
        if (Str::lower($database) === Str::lower(self::MAIN_DATABASE)) {
            throw new RuntimeException("Refusing to continue: [{$session}] is connected to the main SQLiGuard database.");
        }

        if ($database !== self::TEST_DATABASE || $username !== self::TEST_USERNAME) {
            throw new RuntimeException("Refusing to continue: [{$session}] is connected to [{$database}] as [{$username}].");
        }
    }

    private function second(): Connection
    {
        return DB::connection(self::SECOND_SESSION);
    }
}
