<?php

namespace App\Demonstrations;

use Illuminate\Container\Attributes\Database;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The single authoritative definition of the fictitious lab demonstration
 * data, and the only code that writes it. Used by LabDemoSeeder and by the
 * administrator reset on the Lab Controls page.
 *
 * A reset replaces the contents of exactly the five tables in TABLES with
 * the sample rows below (fixed IDs, no duplicates):
 *
 * - through the application connection (`pgsql`), never the restricted
 *   `lab` connection, which stays SELECT-only;
 * - inside one transaction: if any statement fails, everything is rolled
 *   back and the previous data stays;
 * - deleting child tables before their parents and inserting parents before
 *   their children (lab.demo_account_credentials references lab.demo_accounts);
 * - with plain DELETE and INSERT only: no TRUNCATE, CASCADE, schema,
 *   permission or sequence statements (the tables have no sequences).
 *
 * A failure is reported with one fixed message and no previous exception,
 * so no SQL, bindings (which include password digests) or connection
 * details can reach a log, a page or the console.
 *
 * Fake credentials: only demo.analyst has a known password, because it is
 * published as a sample input. Every other fake account receives a new
 * cryptographically random password on each reset; it is hashed immediately
 * and never stored, printed or logged, so nobody knows it. The digests are
 * unsalted SHA-256, which is acceptable ONLY for this fake lab data (see
 * docs/architecture.md section 4.4). Real SQLiGuard accounts use bcrypt.
 */
class LabDemoDataResetter
{
    public const string CONNECTION = 'pgsql';

    public const int PUBLISHED_SAMPLE_ACCOUNT_ID = 2;

    /**
     * The one fake password that is intentionally public (tautology sample input).
     */
    public const string PUBLISHED_SAMPLE_PASSWORD = 'Analyst-Lab-2026';

    public const int RANDOM_PASSWORD_LENGTH = 20;

    /**
     * The only tables a reset may write, in insert order (parents first).
     *
     * @var list<string>
     */
    public const array TABLES = [
        'lab.demo_accounts',
        'lab.demo_account_credentials',
        'lab.demo_products',
        'lab.demo_internal_projects',
        'lab.demo_documents',
    ];

    /**
     * Delete order: lab.demo_account_credentials (child) before lab.demo_accounts.
     *
     * @var list<string>
     */
    public const array DELETE_ORDER = [
        'lab.demo_account_credentials',
        'lab.demo_accounts',
        'lab.demo_products',
        'lab.demo_internal_projects',
        'lab.demo_documents',
    ];

    public const string FAILURE_MESSAGE = 'The lab demonstration data could not be reset.';

    /**
     * Fake lab accounts, keyed by their fixed IDs.
     *
     * @var array<int, array{username: string, display_name: string, account_type: string}>
     */
    private const array DEMO_ACCOUNTS = [
        1 => ['username' => 'demo.admin', 'display_name' => 'Demo Administrator (fictional)', 'account_type' => 'administrator'],
        2 => ['username' => 'demo.analyst', 'display_name' => 'Demo Analyst (fictional)', 'account_type' => 'analyst'],
        3 => ['username' => 'demo.student', 'display_name' => 'Demo Student (fictional)', 'account_type' => 'student'],
        4 => ['username' => 'demo.guest', 'display_name' => 'Demo Guest (fictional)', 'account_type' => 'guest'],
    ];

    /**
     * @var list<array{id: int, name: string, category: string, price: string, is_published: bool}>
     */
    private const array DEMO_PRODUCTS = [
        ['id' => 1, 'name' => 'Demo Notebook A5', 'category' => 'stationery', 'price' => '3.50', 'is_published' => true],
        ['id' => 2, 'name' => 'Demo Gel Pen Set', 'category' => 'stationery', 'price' => '5.25', 'is_published' => true],
        ['id' => 3, 'name' => 'Demo Desk Organizer', 'category' => 'stationery', 'price' => '12.00', 'is_published' => true],
        ['id' => 4, 'name' => 'Demo Prototype Smart Pen', 'category' => 'stationery', 'price' => '99.00', 'is_published' => false],
        ['id' => 5, 'name' => 'Demo USB-C Cable', 'category' => 'electronics', 'price' => '7.99', 'is_published' => true],
        ['id' => 6, 'name' => 'Demo Wireless Mouse', 'category' => 'electronics', 'price' => '18.40', 'is_published' => true],
    ];

    /**
     * @var list<array{id: int, codename: string, classification: string, budget: string}>
     */
    private const array DEMO_INTERNAL_PROJECTS = [
        ['id' => 101, 'codename' => 'FAKE Project Kestrel', 'classification' => 'internal-only', 'budget' => '125000.00'],
        ['id' => 102, 'codename' => 'FAKE Project Lantern', 'classification' => 'confidential', 'budget' => '480000.00'],
        ['id' => 103, 'codename' => 'FAKE Project Meridian', 'classification' => 'restricted', 'budget' => '72500.00'],
    ];

    /**
     * @var list<array{id: int, title: string, owner_team: string, visibility: string}>
     */
    private const array DEMO_DOCUMENTS = [
        ['id' => 1, 'title' => 'Team Alpha public roadmap (fictional)', 'owner_team' => 'team-alpha', 'visibility' => 'public'],
        ['id' => 2, 'title' => 'Team Alpha draft budget (fictional)', 'owner_team' => 'team-alpha', 'visibility' => 'private'],
        ['id' => 3, 'title' => 'Team Alpha incident notes (fictional)', 'owner_team' => 'team-alpha', 'visibility' => 'private'],
        ['id' => 4, 'title' => 'Team Beta public FAQ (fictional)', 'owner_team' => 'team-beta', 'visibility' => 'public'],
        ['id' => 5, 'title' => 'Team Beta hiring plan (fictional)', 'owner_team' => 'team-beta', 'visibility' => 'private'],
    ];

    public function __construct(#[Database(self::CONNECTION)] private readonly Connection $connection) {}

    /**
     * A new unguessable password (letters, numbers and symbols chosen with
     * random_int(), a CSPRNG). Callers must hash it and discard it.
     */
    public static function randomPassword(): string
    {
        return Str::password(self::RANDOM_PASSWORD_LENGTH);
    }

    /**
     * The number of sample rows a reset restores in each table, in insert order.
     *
     * @return array<string, int>
     */
    public static function expectedRowCounts(): array
    {
        return [
            'lab.demo_accounts' => count(self::DEMO_ACCOUNTS),
            'lab.demo_account_credentials' => count(self::DEMO_ACCOUNTS),
            'lab.demo_products' => count(self::DEMO_PRODUCTS),
            'lab.demo_internal_projects' => count(self::DEMO_INTERNAL_PROJECTS),
            'lab.demo_documents' => count(self::DEMO_DOCUMENTS),
        ];
    }

    /**
     * The name of the connection this resetter writes through.
     */
    public function connectionName(): string
    {
        return (string) $this->connection->getName();
    }

    /**
     * Replace the five lab tables' contents with the sample rows.
     *
     * @throws LogicException when given the restricted lab connection (nothing is written)
     * @throws RuntimeException with FAILURE_MESSAGE when the reset fails (everything is rolled back)
     */
    public function reset(): void
    {
        $this->ensureNotTheRestrictedLabConnection();

        try {
            $this->connection->transaction(function (): void {
                foreach (self::DELETE_ORDER as $table) {
                    $this->connection->table($table)->delete();
                }

                foreach ($this->sampleRows() as $table => $rows) {
                    $this->connection->table($table)->insert($rows);
                }
            });
        } catch (Throwable) {
            throw new RuntimeException(self::FAILURE_MESSAGE);
        }
    }

    /**
     * The sample rows keyed by table, in insert order. Credentials get fresh
     * digests on every call; the random passwords exist only inside this call.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function sampleRows(): array
    {
        $rows = [
            'lab.demo_accounts' => array_map(
                fn (int $id, array $account): array => ['id' => $id, ...$account],
                array_keys(self::DEMO_ACCOUNTS),
                self::DEMO_ACCOUNTS,
            ),
            'lab.demo_account_credentials' => array_map(
                fn (int $id): array => ['account_id' => $id, 'password_digest' => self::passwordDigestFor($id)],
                array_keys(self::DEMO_ACCOUNTS),
            ),
            'lab.demo_products' => self::DEMO_PRODUCTS,
            'lab.demo_internal_projects' => self::DEMO_INTERNAL_PROJECTS,
            'lab.demo_documents' => self::DEMO_DOCUMENTS,
        ];

        if (array_keys($rows) !== self::TABLES) {
            throw new LogicException('The lab sample rows must cover exactly the allowed tables, in insert order.');
        }

        return $rows;
    }

    /**
     * SHA-256 hex digest of the account's fake password.
     */
    private static function passwordDigestFor(int $accountId): string
    {
        $password = $accountId === self::PUBLISHED_SAMPLE_ACCOUNT_ID
            ? self::PUBLISHED_SAMPLE_PASSWORD
            : self::randomPassword();

        return hash('sha256', $password);
    }

    /**
     * Writes must never use the restricted lab account (it is SELECT-only
     * and must stay that way), so refuse its connection by name or account.
     */
    private function ensureNotTheRestrictedLabConnection(): void
    {
        $labUsername = config('database.connections.lab.username');

        if ($this->connection->getName() === 'lab'
            || (filled($labUsername) && $this->connection->getConfig('username') === $labUsername)) {
            throw new LogicException('The lab demonstration data must never be written through the restricted lab connection.');
        }
    }
}
