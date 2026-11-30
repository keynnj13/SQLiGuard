<?php

namespace Tests\Feature\Demonstrations;

use App\Demonstrations\LabDemoDataResetter;
use Database\Seeders\LabDemoSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * The shared lab data reset, run against an isolated in-memory SQLite
 * database with an attached `lab` schema that mirrors the five tables. It
 * never touches sqliguardDB: the `pgsql` connection is pointed at a closed
 * port for every test, so even a mistaken resolution could not reach it.
 *
 * The test schema is stricter than PostgreSQL: the credentials foreign key
 * is ON DELETE RESTRICT (PostgreSQL has CASCADE), so a parent-first delete
 * would fail here. PostgreSQL-specific transaction behaviour is not
 * exercised (see docs/architecture.md section 11.7).
 *
 * Generated fake passwords are never available to the test; only digests
 * are compared, and the published sample digest is derived from its constant.
 */
class LabDemoDataResetterTest extends TestCase
{
    private const string TEST_CONNECTION = 'lab_reset_test';

    private Connection $connection;

    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->isolateApplicationPostgres();

        config(['database.connections.'.self::TEST_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        $this->connection = DB::connection(self::TEST_CONNECTION);
        $this->connection->statement("ATTACH DATABASE ':memory:' AS lab");
        $this->connection->statement('CREATE TABLE lab.demo_accounts (id INTEGER PRIMARY KEY, username VARCHAR(64) NOT NULL UNIQUE, display_name VARCHAR(100) NOT NULL, account_type VARCHAR(20) NOT NULL)');
        $this->connection->statement('CREATE TABLE lab.demo_account_credentials (account_id INTEGER PRIMARY KEY REFERENCES demo_accounts(id) ON DELETE RESTRICT, password_digest CHAR(64) NOT NULL)');
        $this->connection->statement('CREATE TABLE lab.demo_products (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL, category VARCHAR(50) NOT NULL, price NUMERIC NOT NULL, is_published BOOLEAN NOT NULL)');
        $this->connection->statement('CREATE TABLE lab.demo_internal_projects (id INTEGER PRIMARY KEY, codename VARCHAR(100) NOT NULL, classification VARCHAR(50) NOT NULL, budget NUMERIC NOT NULL)');
        $this->connection->statement("CREATE TABLE lab.demo_documents (id INTEGER PRIMARY KEY, title VARCHAR(150) NOT NULL, owner_team VARCHAR(50) NOT NULL, visibility VARCHAR(10) NOT NULL CHECK (visibility IN ('public', 'private')))");

        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if ($query->connectionName === self::TEST_CONNECTION) {
                $this->statements[] = $query->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        DB::purge(self::TEST_CONNECTION);

        parent::tearDown();
    }

    /**
     * Safety net: nothing in this test may reach the development database.
     */
    private function isolateApplicationPostgres(): void
    {
        DB::purge('pgsql');
        config([
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.port' => 1,
            'database.connections.pgsql.database' => 'sqliguard_unreachable_test_target',
            'database.connections.pgsql.password' => '',
        ]);
    }

    private function resetter(): LabDemoDataResetter
    {
        return new LabDemoDataResetter($this->connection);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $table): array
    {
        return $this->connection->table($table)->orderBy($table === 'lab.demo_account_credentials' ? 'account_id' : 'id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    public function test_the_allowlist_order_and_counts_match_the_five_lab_tables(): void
    {
        $tables = ['lab.demo_accounts', 'lab.demo_account_credentials', 'lab.demo_products', 'lab.demo_internal_projects', 'lab.demo_documents'];

        $this->assertSame($tables, LabDemoDataResetter::TABLES);
        $this->assertEqualsCanonicalizing($tables, LabDemoDataResetter::DELETE_ORDER, 'Deletes cover exactly the allowed tables.');
        $this->assertLessThan(
            array_search('lab.demo_accounts', LabDemoDataResetter::DELETE_ORDER, true),
            array_search('lab.demo_account_credentials', LabDemoDataResetter::DELETE_ORDER, true),
            'Credentials (child) are deleted before accounts (parent).',
        );
        $this->assertSame([
            'lab.demo_accounts' => 4,
            'lab.demo_account_credentials' => 4,
            'lab.demo_products' => 6,
            'lab.demo_internal_projects' => 3,
            'lab.demo_documents' => 5,
        ], LabDemoDataResetter::expectedRowCounts());
        $this->assertSame('pgsql', LabDemoDataResetter::CONNECTION);
    }

    public function test_the_container_resolves_the_resetter_on_the_application_connection(): void
    {
        $this->assertSame('pgsql', $this->app->make(LabDemoDataResetter::class)->connectionName());
    }

    public function test_a_reset_restores_exactly_the_original_sample_records(): void
    {
        $this->resetter()->reset();

        $this->assertSame([
            ['id' => 1, 'username' => 'demo.admin', 'display_name' => 'Demo Administrator (fictional)', 'account_type' => 'administrator'],
            ['id' => 2, 'username' => 'demo.analyst', 'display_name' => 'Demo Analyst (fictional)', 'account_type' => 'analyst'],
            ['id' => 3, 'username' => 'demo.student', 'display_name' => 'Demo Student (fictional)', 'account_type' => 'student'],
            ['id' => 4, 'username' => 'demo.guest', 'display_name' => 'Demo Guest (fictional)', 'account_type' => 'guest'],
        ], $this->rows('lab.demo_accounts'));

        $this->assertSame([
            [1, 'Demo Notebook A5', 'stationery', '3.50', 1],
            [2, 'Demo Gel Pen Set', 'stationery', '5.25', 1],
            [3, 'Demo Desk Organizer', 'stationery', '12.00', 1],
            [4, 'Demo Prototype Smart Pen', 'stationery', '99.00', 0],
            [5, 'Demo USB-C Cable', 'electronics', '7.99', 1],
            [6, 'Demo Wireless Mouse', 'electronics', '18.40', 1],
        ], array_map(fn (array $row): array => [$row['id'], $row['name'], $row['category'], number_format((float) $row['price'], 2, '.', ''), (int) $row['is_published']], $this->rows('lab.demo_products')));

        $this->assertSame([
            [101, 'FAKE Project Kestrel', 'internal-only', '125000.00'],
            [102, 'FAKE Project Lantern', 'confidential', '480000.00'],
            [103, 'FAKE Project Meridian', 'restricted', '72500.00'],
        ], array_map(fn (array $row): array => [$row['id'], $row['codename'], $row['classification'], number_format((float) $row['budget'], 2, '.', '')], $this->rows('lab.demo_internal_projects')));

        $this->assertSame([
            ['id' => 1, 'title' => 'Team Alpha public roadmap (fictional)', 'owner_team' => 'team-alpha', 'visibility' => 'public'],
            ['id' => 2, 'title' => 'Team Alpha draft budget (fictional)', 'owner_team' => 'team-alpha', 'visibility' => 'private'],
            ['id' => 3, 'title' => 'Team Alpha incident notes (fictional)', 'owner_team' => 'team-alpha', 'visibility' => 'private'],
            ['id' => 4, 'title' => 'Team Beta public FAQ (fictional)', 'owner_team' => 'team-beta', 'visibility' => 'public'],
            ['id' => 5, 'title' => 'Team Beta hiring plan (fictional)', 'owner_team' => 'team-beta', 'visibility' => 'private'],
        ], $this->rows('lab.demo_documents'));

        $this->assertSame([1, 2, 3, 4], array_column($this->rows('lab.demo_account_credentials'), 'account_id'));
    }

    public function test_only_the_published_sample_password_is_known_and_the_others_rotate(): void
    {
        $this->resetter()->reset();
        $first = array_column($this->rows('lab.demo_account_credentials'), 'password_digest', 'account_id');
        $this->resetter()->reset();
        $second = array_column($this->rows('lab.demo_account_credentials'), 'password_digest', 'account_id');

        $publishedDigest = hash('sha256', LabDemoDataResetter::PUBLISHED_SAMPLE_PASSWORD);
        $this->assertTrue($first[2] === $publishedDigest && $second[2] === $publishedDigest, 'demo.analyst keeps the published sample password.');

        foreach ([1, 3, 4] as $accountId) {
            $this->assertSame(1, preg_match('/\A[0-9a-f]{64}\z/', $first[$accountId]), "Account {$accountId} has a SHA-256 hex digest.");
            $this->assertTrue($first[$accountId] !== $publishedDigest, "Account {$accountId} does not use the published password.");
            $this->assertTrue($first[$accountId] !== $second[$accountId], "Account {$accountId} gets a new random password on every reset.");
        }
        $this->assertSame(3, count(array_unique([$first[1], $first[3], $first[4]])), 'Each hidden fake password is different.');
    }

    public function test_a_reset_replaces_added_and_changed_lab_records(): void
    {
        $this->resetter()->reset();
        $this->connection->table('lab.demo_products')->where('id', 1)->update(['name' => 'Changed by hand']);
        $this->connection->table('lab.demo_products')->insert(['id' => 99, 'name' => 'Added by hand', 'category' => 'misc', 'price' => 1, 'is_published' => true]);
        $this->connection->table('lab.demo_documents')->where('id', 5)->delete();

        $this->resetter()->reset();

        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($this->rows('lab.demo_products'), 'id'));
        $this->assertSame('Demo Notebook A5', $this->rows('lab.demo_products')[0]['name']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($this->rows('lab.demo_documents'), 'id'));
        foreach (LabDemoDataResetter::expectedRowCounts() as $table => $count) {
            $this->assertSame($count, $this->connection->table($table)->count(), $table);
        }
    }

    public function test_statements_are_plain_deletes_then_inserts_on_the_allowed_tables_in_dependency_order(): void
    {
        $this->resetter()->reset();
        $this->statements = [];

        $this->resetter()->reset();

        $this->assertSame([
            'delete from "lab"."demo_account_credentials"',
            'delete from "lab"."demo_accounts"',
            'delete from "lab"."demo_products"',
            'delete from "lab"."demo_internal_projects"',
            'delete from "lab"."demo_documents"',
            'insert into "lab"."demo_accounts"',
            'insert into "lab"."demo_account_credentials"',
            'insert into "lab"."demo_products"',
            'insert into "lab"."demo_internal_projects"',
            'insert into "lab"."demo_documents"',
        ], array_map(fn (string $sql): string => preg_replace('/^((?:delete from|insert into) "lab"\."demo_[a-z_]+").*$/s', '$1', $sql), $this->statements));

        foreach ($this->statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(truncate|cascade|drop|alter|create|grant|revoke|sequence|setval)\b/i', $sql);
        }
    }

    public function test_any_failure_rolls_back_everything_and_reports_one_fixed_message(): void
    {
        $this->resetter()->reset();
        $this->connection->table('lab.demo_products')->where('id', 1)->update(['name' => 'Changed by hand']);
        $credentialsBefore = $this->rows('lab.demo_account_credentials');
        // The last insert fails, after every delete and the other inserts ran.
        $this->connection->statement("CREATE TRIGGER lab.reject_documents BEFORE INSERT ON demo_documents BEGIN SELECT RAISE(ABORT, 'SECRET-TRIGGER-DETAIL-5521'); END");

        try {
            $this->resetter()->reset();
            $this->fail('The reset should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame(LabDemoDataResetter::FAILURE_MESSAGE, $exception->getMessage());
            $this->assertNull($exception->getPrevious(), 'No database exception (SQL, bindings, digests) is chained.');
        }

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertSame('Changed by hand', $this->rows('lab.demo_products')[0]['name'], 'The deletes and inserts were rolled back.');
        $this->assertSame($credentialsBefore, $this->rows('lab.demo_account_credentials'), 'The fake credentials were not replaced.');
        $this->assertSame(5, $this->connection->table('lab.demo_documents')->count());
    }

    public function test_a_parent_first_delete_would_fail_against_the_restrict_foreign_key(): void
    {
        $this->resetter()->reset();

        $this->expectException(QueryException::class);

        $this->connection->table('lab.demo_accounts')->delete();
    }

    public function test_the_restricted_lab_connection_is_refused_before_anything_runs(): void
    {
        $labQueries = 0;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$labQueries): void {
            $labQueries += $query->connectionName === 'lab' ? 1 : 0;
        });

        try {
            (new LabDemoDataResetter(DB::connection('lab')))->reset();
            $this->fail('The lab connection must be refused.');
        } catch (LogicException) {
            $this->assertSame(0, $labQueries);
        }

        config(['database.connections.lab_alias' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'username' => 'sqliguard_lab_alias_test',
        ]]);
        config(['database.connections.lab.username' => 'sqliguard_lab_alias_test']);

        $this->expectException(LogicException::class);

        (new LabDemoDataResetter(DB::connection('lab_alias')))->reset();
    }

    public function test_the_seeder_delegates_to_the_shared_resetter(): void
    {
        $resetter = $this->mock(LabDemoDataResetter::class);
        $resetter->shouldReceive('reset')->once();

        $this->seed(LabDemoSeeder::class);
    }

    public function test_the_seeder_keeps_its_public_names_as_aliases_of_the_resetter(): void
    {
        $this->assertSame(LabDemoDataResetter::PUBLISHED_SAMPLE_PASSWORD, LabDemoSeeder::PUBLISHED_SAMPLE_PASSWORD);
        $this->assertSame(LabDemoDataResetter::PUBLISHED_SAMPLE_ACCOUNT_ID, LabDemoSeeder::PUBLISHED_SAMPLE_ACCOUNT_ID);
        $this->assertSame(LabDemoDataResetter::RANDOM_PASSWORD_LENGTH, LabDemoSeeder::RANDOM_PASSWORD_LENGTH);

        $seederSource = file_get_contents(database_path('seeders/LabDemoSeeder.php'));
        $this->assertDoesNotMatchRegularExpression('/->(insert|delete|update|truncate)\(|lab\.demo_/', $seederSource, 'The seeder holds no data or writes of its own.');
    }
}
