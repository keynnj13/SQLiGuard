<?php

namespace Tests\Feature\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The identity check of UsesPostgresTestDatabase, which runs on every
 * PostgreSQL test before anything is migrated or written. It connects to
 * nothing: it checks what PostgreSQL would report.
 */
class PostgresTestDatabaseGuardTest extends TestCase
{
    use UsesPostgresTestDatabase;

    private function removeCommittedRows(): void
    {
        $this->fail('The guard test never connects, so it never removes rows.');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedIdentities(): array
    {
        return [
            'main database as the application role' => ['sqliguardDB', 'sqliguard_app'],
            'main database as the test role' => ['sqliguardDB', 'sqliguard_test'],
            'main database in another letter case' => ['SQLIGUARDDB', 'sqliguard_test'],
            'another database' => ['postgres', 'sqliguard_test'],
            'test database as another role' => ['sqliguard_test', 'postgres'],
        ];
    }

    #[DataProvider('refusedIdentities')]
    public function test_refuses_any_database_or_role_other_than_the_isolated_test_database(string $database, string $username): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to continue');

        self::refuseUnlessTestDatabase('pgsql', $database, $username);
    }

    public function test_accepts_the_isolated_test_database_and_role(): void
    {
        self::refuseUnlessTestDatabase('pgsql', 'sqliguard_test', 'sqliguard_test');

        $this->addToAssertionCount(1);
    }
}
