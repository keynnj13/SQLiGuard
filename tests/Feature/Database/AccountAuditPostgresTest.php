<?php

namespace Tests\Feature\Database;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Account management on real PostgreSQL: each change and its audit entries
 * commit or roll back together; changes, authorization and the
 * active-account rules are decided against the locked, committed rows; and
 * the unique email index decides concurrent duplicates, as seen from a second
 * session. Runs ONLY against the isolated `sqliguard_test` database, never
 * sqliguardDB (see UsesPostgresTestDatabase).
 */
#[Group('postgres-test-database')]
class AccountAuditPostgresTest extends TestCase
{
    use UsesPostgresTestDatabase;

    private const array MIGRATIONS = [
        'database/migrations/0001_01_01_000000_create_users_table.php',
        'database/migrations/2026_11_05_132824_add_role_and_is_active_to_users_table.php',
        'database/migrations/2026_12_08_101449_add_super_administrator_to_users_role.php',
        'database/migrations/2026_12_08_112942_create_audit_logs_table.php',
    ];

    private const string PASSWORD = 'Valid-Lab-Pass-42!';

    private const string LAST_ADMINISTRATOR_MESSAGE = 'At least one active administrator must remain. Activate or promote another administrator first.';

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

    /**
     * Runs $change once, right after the request has loaded $target for its
     * route and before its transaction locks the rows.
     */
    private function afterRouteBinding(User $target, callable $change): void
    {
        $changed = false;

        DB::listen(function (QueryExecuted $query) use ($target, $change, &$changed): void {
            if (! $changed && $query->connectionName === 'pgsql'
                && str_starts_with($query->sql, 'select * from "users" where "id" = ?')
                && ! str_contains($query->sql, 'for update')
                && (int) ($query->bindings[0] ?? 0) === $target->id) {
                $changed = true;
                $change();
            }
        });
    }

    /**
     * Runs $change once, right after the request's email uniqueness check
     * passed and before its transaction.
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

    /**
     * Inserts and commits an account through the second session, as another
     * request would.
     */
    private function insertThroughSecondSession(string $name, string $email, Role $role = Role::Student): void
    {
        $this->second()->table('users')->insert([
            'name' => $name,
            'email' => $email,
            'password' => 'not-a-real-hash',
            'role' => $role->value,
            'is_active' => true,
        ]);
    }

    /**
     * @return list<array{action: string, actor_name: ?string, target_name: ?string, details: array<string, mixed>}>
     */
    private function committedEntries(): array
    {
        return $this->second()->table('audit_logs')->orderBy('id')->get()
            ->map(fn (object $entry): array => [
                'action' => $entry->action,
                'actor_name' => $entry->actor_name,
                'target_name' => $entry->target_name,
                'details' => json_decode($entry->details, true),
            ])->all();
    }

    public function test_each_account_change_and_its_entries_are_committed_together(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Sam Super']);
        User::factory()->administrator()->create();
        $this->actingAs($superAdministrator);

        $this->post(route('admin.users.store'), [
            'name' => 'Grace Tester',
            'email' => 'grace@example.test',
            'role' => Role::Student->value,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('admin.users.index'));
        $account = User::query()->where('email', 'grace@example.test')->sole();
        $this->put(route('admin.users.update', $account), [
            'name' => 'Grace Renamed',
            'email' => 'renamed@example.test',
            'role' => Role::Administrator->value,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ])->assertRedirect(route('admin.users.index'));
        $this->patch(route('admin.users.deactivate', $account))->assertSessionHasNoErrors();
        $this->patch(route('admin.users.activate', $account))->assertSessionHasNoErrors();

        $committed = $this->second()->table('users')->where('id', $account->id)->sole();
        $this->assertSame(['Grace Renamed', 'renamed@example.test', 'administrator', true], [$committed->name, $committed->email, $committed->role, $committed->is_active]);
        $this->assertSame([
            ['action' => 'account.created', 'actor_name' => 'Sam Super', 'target_name' => 'Grace Tester', 'details' => ['role' => 'student']],
            ['action' => 'account.updated', 'actor_name' => 'Sam Super', 'target_name' => 'Grace Renamed', 'details' => ['fields_changed' => ['name', 'email']]],
            ['action' => 'account.password_changed', 'actor_name' => 'Sam Super', 'target_name' => 'Grace Renamed', 'details' => []],
            ['action' => 'account.role_changed', 'actor_name' => 'Sam Super', 'target_name' => 'Grace Renamed', 'details' => ['to_role' => 'administrator', 'from_role' => 'student']],
            ['action' => 'account.deactivated', 'actor_name' => 'Sam Super', 'target_name' => 'Grace Renamed', 'details' => ['target_role' => 'administrator']],
            ['action' => 'account.activated', 'actor_name' => 'Sam Super', 'target_name' => 'Grace Renamed', 'details' => ['target_role' => 'administrator']],
        ], $this->committedEntries());

        $raw = json_encode($this->second()->table('audit_logs')->get());
        foreach (['@example.test', self::PASSWORD, 'New-Lab-Pass-77?', '$2y$'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function accountChanges(): array
    {
        return [
            'create' => ['create'],
            'update' => ['update'],
            'activate' => ['activate'],
            'deactivate' => ['deactivate'],
        ];
    }

    #[DataProvider('accountChanges')]
    public function test_when_the_audit_entry_cannot_be_written_the_account_change_is_rolled_back(string $change): void
    {
        Exceptions::fake();
        $superAdministrator = User::factory()->superAdministrator()->create();
        $student = User::factory()->create();
        $inactive = User::factory()->inactive()->create();
        $accountsBefore = $this->second()->table('users')->orderBy('id')->get();

        // Another session holds a lock that makes the audit insert wait; the
        // request gives up after 500 ms, after its account change was written.
        $this->second()->beginTransaction();
        $this->second()->statement('LOCK TABLE audit_logs IN SHARE MODE');
        DB::statement("SET lock_timeout = '500ms'");
        $this->actingAs($superAdministrator);

        $response = match ($change) {
            'create' => $this->post(route('admin.users.store'), [
                'name' => 'Grace Tester',
                'email' => 'grace@example.test',
                'role' => Role::Student->value,
                'password' => self::PASSWORD,
                'password_confirmation' => self::PASSWORD,
            ]),
            'update' => $this->put(route('admin.users.update', $student), [
                'name' => 'Renamed Tester',
                'email' => 'renamed@example.test',
                'role' => Role::Administrator->value,
                'password' => 'New-Lab-Pass-77?',
                'password_confirmation' => 'New-Lab-Pass-77?',
            ]),
            'activate' => $this->patch(route('admin.users.activate', $inactive)),
            'deactivate' => $this->patch(route('admin.users.deactivate', $student)),
        };

        $response->assertInternalServerError();
        $this->assertEquals($accountsBefore, $this->second()->table('users')->orderBy('id')->get());
        $this->second()->commit();
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_an_activation_already_committed_by_another_session_is_not_recorded_again(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->inactive()->create();
        $this->afterRouteBinding($student, fn () => $this->second()->table('users')->where('id', $student->id)->update(['is_active' => true]));

        $this->actingAs($administrator)->patch(route('admin.users.activate', $student))->assertSessionHasNoErrors();

        $this->assertTrue($this->second()->table('users')->where('id', $student->id)->value('is_active'));
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_a_rename_already_committed_by_another_session_is_not_recorded_again(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester']);
        $this->afterRouteBinding($student, fn () => $this->second()->table('users')->where('id', $student->id)->update(['name' => 'Renamed Tester']));

        $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => 'Renamed Tester',
            'email' => $student->email,
            'role' => Role::Student->value,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Renamed Tester', $this->second()->table('users')->where('id', $student->id)->value('name'));
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_a_deactivation_made_unsafe_by_another_session_is_refused_without_an_entry(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $administrator = User::factory()->administrator()->create();
        $otherAdministrator = User::factory()->administrator()->create();

        // After the request loaded its target, another session deactivates the
        // only other active administrator, leaving the target as the last one.
        $this->afterRouteBinding($administrator, fn () => $this->second()->table('users')->where('id', $otherAdministrator->id)->update(['is_active' => false]));

        $response = $this->actingAs($superAdministrator)->patch(route('admin.users.deactivate', $administrator));

        $response->assertSessionHasErrors(['account' => self::LAST_ADMINISTRATOR_MESSAGE]);
        $this->assertTrue($this->second()->table('users')->where('id', $administrator->id)->value('is_active'));
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_two_super_admins_deactivating_each_other_leave_one_active_super_admin(): void
    {
        $first = User::factory()->superAdministrator()->create();
        $second = User::factory()->superAdministrator()->create();

        // The other request (first deactivates second) commits after this one
        // (second deactivates first) loaded its target.
        $this->afterRouteBinding($first, fn () => $this->second()->table('users')->where('id', $second->id)->update(['is_active' => false]));

        $this->actingAs($second)->patch(route('admin.users.deactivate', $first))->assertForbidden();

        $this->assertSame([$first->id], $this->second()->table('users')->where('role', 'super_administrator')->where('is_active', true)->pluck('id')->all());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_a_deactivation_waits_for_another_holding_the_same_rows_and_is_then_decided_on_their_outcome(): void
    {
        Exceptions::fake();
        $first = User::factory()->superAdministrator()->create();
        $second = User::factory()->superAdministrator()->create();

        // Another request (first deactivates second) holds the same row locks
        // as this one (second deactivates first) needs, in the same order.
        $this->second()->beginTransaction();
        $this->second()->select(
            'select id from users where id in (?, ?) or (role in (?, ?) and is_active = true) order by id for update',
            [$first->id, $second->id, 'administrator', 'super_administrator'],
        );
        $this->second()->table('users')->where('id', $second->id)->update(['is_active' => false]);

        DB::statement("SET lock_timeout = '500ms'");
        $this->actingAs($second)->patch(route('admin.users.deactivate', $first))->assertInternalServerError();
        $this->assertTrue((bool) DB::table('users')->where('id', $first->id)->value('is_active'), 'The waiting request changed nothing.');

        $this->second()->commit();
        DB::statement('RESET lock_timeout');
        $this->actingAs($second)->patch(route('admin.users.deactivate', $first))->assertForbidden();

        $this->assertSame([$first->id], $this->second()->table('users')->where('role', 'super_administrator')->where('is_active', true)->pluck('id')->all());
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    public function test_a_student_promoted_by_another_session_can_no_longer_be_edited_by_an_administrator(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester']);
        $this->afterRouteBinding($student, fn () => $this->second()->table('users')->where('id', $student->id)->update(['role' => 'administrator']));

        $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => 'Renamed',
            'email' => $student->email,
            'role' => Role::Student->value,
        ])->assertForbidden();

        $this->assertSame(['Grace Tester', 'administrator'], [
            $this->second()->table('users')->where('id', $student->id)->value('name'),
            $this->second()->table('users')->where('id', $student->id)->value('role'),
        ]);
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emailWritingRequests(): array
    {
        return [
            'create' => ['create'],
            'update' => ['update'],
        ];
    }

    /**
     * Another request commits the same email after this one's uniqueness
     * check passed: the unique index decides, and this request gets the
     * normal field error.
     */
    #[DataProvider('emailWritingRequests')]
    public function test_a_concurrent_duplicate_email_returns_the_email_field_error_without_leaking_or_logging_anything(string $request): void
    {
        Exceptions::fake();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message;
        });
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester']);
        $this->afterTheEmailCheck(fn () => $this->insertThroughSecondSession('Winning Request', 'race@example.test'));
        $payload = [
            'name' => 'Losing Request',
            'email' => 'race@example.test',
            'role' => Role::Student->value,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];

        $response = $this->actingAs($administrator)->from(route('admin.users.index'))->{$request === 'create' ? 'post' : 'put'}(
            $request === 'create' ? route('admin.users.store') : route('admin.users.update', $student),
            $payload,
        );

        $response->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors(['email' => 'The email has already been taken.']);
        foreach (['users_email_unique', 'insert into', 'update "users"', 'SQLSTATE', '$2y$', self::PASSWORD] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $response->getContent());
            $this->assertStringNotContainsString($forbidden, json_encode(session()->all()));
        }

        $this->assertSame(['Winning Request'], $this->second()->table('users')->where('email', 'race@example.test')->pluck('name')->all());
        $this->assertSame('Grace Tester', $this->second()->table('users')->where('id', $student->id)->value('name'));
        $this->assertSame(0, $this->second()->table('audit_logs')->count());
        $this->assertSame([], $logged);
        Exceptions::assertNothingReported();
        $this->assertSame('UNIQUE (email)', $this->second()->selectOne(
            "select pg_get_constraintdef(oid) as definition from pg_constraint where conrelid = 'public.users'::regclass and conname = 'users_email_unique'"
        )->definition);
    }

    /**
     * The single locking query of each change: [whether it also locks every
     * active Administrator and Super Admin].
     *
     * @return array<string, array{string, bool}>
     */
    public static function lockScopes(): array
    {
        return [
            'create' => ['create', false],
            'activate' => ['activate', false],
            'update without a role (own account)' => ['update own', false],
            'update with a role' => ['update', true],
            'deactivate' => ['deactivate', true],
        ];
    }

    /**
     * Each change takes all its row locks in one query ordered by id (the
     * acting account, the target and, only when the change could lower an
     * active count, the active Administrators and Super Admins), so
     * concurrent requests lock rows in the same order and cannot deadlock.
     */
    #[DataProvider('lockScopes')]
    public function test_each_change_takes_its_row_locks_in_one_query_ordered_by_id(string $change, bool $locksActiveRoleHolders): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        User::factory()->administrator()->create();
        $student = User::factory()->create();
        $inactive = User::factory()->inactive()->create();
        $lockingQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$lockingQueries): void {
            if (str_contains($query->sql, 'for update')) {
                $lockingQueries[] = $query->sql;
            }
        });
        $this->actingAs($superAdministrator);

        match ($change) {
            'create' => $this->post(route('admin.users.store'), [
                'name' => 'Grace Tester',
                'email' => 'grace@example.test',
                'role' => Role::Student->value,
                'password' => self::PASSWORD,
                'password_confirmation' => self::PASSWORD,
            ]),
            'activate' => $this->patch(route('admin.users.activate', $inactive)),
            'update own' => $this->put(route('admin.users.update', $superAdministrator), ['name' => 'Renamed', 'email' => $superAdministrator->email]),
            'update' => $this->put(route('admin.users.update', $student), ['name' => 'Renamed', 'email' => $student->email, 'role' => Role::Student->value]),
            'deactivate' => $this->patch(route('admin.users.deactivate', $student)),
        };

        $this->assertCount(1, $lockingQueries);
        $this->assertStringStartsWith('select * from "users" where ("users"."id" in (', $lockingQueries[0]);
        $this->assertStringEndsWith(') order by "id" asc for update', $lockingQueries[0]);
        $this->assertSame($locksActiveRoleHolders, str_contains($lockingQueries[0], 'or ("role" = ? and "is_active" = ?) or ("role" = ? and "is_active" = ?)'));
        $this->assertSame(1, $this->second()->table('audit_logs')->count());
    }
}
