<?php

namespace Tests\Feature\Models;

use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The audit log model on the in-memory SQLite test database. The PostgreSQL
 * constraints and cross-session behaviour are covered by AuditLogPostgresTest.
 */
class AuditLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Record inside a transaction, as every caller must.
     *
     * @param  array<string, mixed>  $details
     */
    private function record(AuditAction $action, ?User $actor, ?User $target, array $details = []): AuditLog
    {
        return DB::transaction(fn (): AuditLog => AuditLog::record($action, $actor, $target, $details));
    }

    public function test_the_table_has_no_column_for_emails_secrets_or_request_metadata(): void
    {
        $this->assertSame(
            ['id', 'occurred_at', 'actor_source', 'actor_user_id', 'actor_name', 'action', 'target_user_id', 'target_name', 'details'],
            Schema::getColumnListing('audit_logs'),
        );
    }

    public function test_a_web_entry_stores_ids_name_snapshots_and_allowlisted_details_only(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Acting Admin', 'email' => 'acting.admin@example.test']);
        $student = User::factory()->create(['name' => 'Target Student', 'email' => 'target.student@example.test']);

        $entry = $this->record(AuditAction::AccountRoleChanged, $administrator, $student, ['to_role' => Role::Administrator, 'from_role' => 'student']);

        $entry->refresh();
        $this->assertSame(AuditActorSource::Web, $entry->actor_source);
        $this->assertSame($administrator->id, $entry->actor_user_id);
        $this->assertSame('Acting Admin', $entry->actor_name);
        $this->assertSame(AuditAction::AccountRoleChanged, $entry->action);
        $this->assertSame($student->id, $entry->target_user_id);
        $this->assertSame('Target Student', $entry->target_name);
        $this->assertSame(['from_role' => 'student', 'to_role' => 'administrator'], $entry->details);
        $this->assertTrue($entry->actor->is($administrator));
        $this->assertTrue($entry->target->is($student));
        $this->assertNotNull($entry->occurred_at);

        $raw = json_encode(DB::table('audit_logs')->sole());
        foreach (['acting.admin@example.test', 'target.student@example.test', $administrator->password, $student->password] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    public function test_a_server_command_entry_has_no_actor(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Console Created']);

        $entry = $this->record(AuditAction::AccountCreated, null, $administrator, ['role' => Role::Administrator]);

        $entry->refresh();
        $this->assertSame(AuditActorSource::Console, $entry->actor_source);
        $this->assertNull($entry->actor_user_id);
        $this->assertNull($entry->actor_name);
        $this->assertNull($entry->actor);
        $this->assertSame('Console Created', $entry->target_name);
    }

    public function test_empty_details_are_stored_as_a_json_object(): void
    {
        $this->record(AuditAction::LabDataReset, User::factory()->administrator()->create(), null);

        $this->assertSame('{}', DB::table('audit_logs')->value('details'));
        $this->assertSame([], AuditLog::query()->sole()->details);
    }

    public function test_the_name_snapshot_keeps_the_name_at_the_time_of_the_action(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Name At The Time']);
        $this->record(AuditAction::LabDataReset, $administrator, null);

        $administrator->forceFill(['name' => 'Renamed Later'])->save();

        $entry = AuditLog::query()->with('actor')->sole();
        $this->assertSame('Name At The Time', $entry->actor_name);
        $this->assertSame('Renamed Later', $entry->actor->name);
    }

    /**
     * One valid call per action, so every enum value is accepted by the
     * table's action check (the migration lists the values literally).
     *
     * @return array<string, array{AuditAction, bool, bool, array<string, mixed>}>
     */
    public static function validEntries(): array
    {
        return [
            'super admin created' => [AuditAction::SuperAdminCreated, false, true, ['initial' => true]],
            'account created (web)' => [AuditAction::AccountCreated, true, true, ['role' => 'student']],
            'account created (console)' => [AuditAction::AccountCreated, false, true, ['role' => 'administrator']],
            'account updated' => [AuditAction::AccountUpdated, true, true, ['fields_changed' => ['name', 'email']]],
            'password changed' => [AuditAction::AccountPasswordChanged, true, true, []],
            'role changed' => [AuditAction::AccountRoleChanged, true, true, ['from_role' => 'student', 'to_role' => 'administrator']],
            'account activated' => [AuditAction::AccountActivated, true, true, ['target_role' => 'super_administrator']],
            'account deactivated' => [AuditAction::AccountDeactivated, true, true, ['target_role' => 'student']],
            'vulnerable mode changed' => [AuditAction::LabVulnerableModeChanged, true, false, ['from' => true, 'to' => false]],
            'lab data reset' => [AuditAction::LabDataReset, true, false, []],
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    #[DataProvider('validEntries')]
    public function test_every_action_can_be_recorded(AuditAction $action, bool $hasActor, bool $hasTarget, array $details): void
    {
        $actor = $hasActor ? User::factory()->administrator()->create() : null;
        $target = $hasTarget ? User::factory()->create() : null;

        $this->record($action, $actor, $target, $details);

        $this->assertSame($action->value, DB::table('audit_logs')->value('action'));
    }

    /**
     * @return array<string, array{AuditAction, array<array-key, mixed>, string}>
     */
    public static function rejectedDetails(): array
    {
        return [
            'unknown key' => [AuditAction::AccountCreated, ['role' => 'student', 'email' => 'leak@example.test'], 'The [email] details key is not allowed for the [account.created] action.'],
            'password key' => [AuditAction::AccountPasswordChanged, ['password' => 'Leaked-Pass-42!'], 'The [password] details key is not allowed for the [account.password_changed] action.'],
            'key from another action' => [AuditAction::AccountActivated, ['from_role' => 'student'], 'The [from_role] details key is not allowed for the [account.activated] action.'],
            'numeric key' => [AuditAction::AccountCreated, ['student'], 'The [0] details key is not allowed for the [account.created] action.'],
            'free text as a role' => [AuditAction::AccountCreated, ['role' => 'Leaked-Free-Text'], 'The [role] details value is not an allowed role value for the [account.created] action.'],
            'value instead of a field name' => [AuditAction::AccountUpdated, ['fields_changed' => ['grace@example.test']], 'The [fields_changed] details value is not an allowed account_fields value for the [account.updated] action.'],
            'text instead of a boolean' => [AuditAction::SuperAdminCreated, ['initial' => 'yes'], 'The [initial] details value is not an allowed boolean value for the [super_admin.created] action.'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $details
     */
    #[DataProvider('rejectedDetails')]
    public function test_details_outside_the_allowlist_are_refused_without_echoing_the_value(AuditAction $action, array $details, string $message): void
    {
        $actor = $action === AuditAction::SuperAdminCreated ? null : User::factory()->administrator()->create();
        $target = User::factory()->create();

        try {
            $this->record($action, $actor, $target, $details);
            $this->fail('The details were accepted.');
        } catch (LogicException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertDatabaseCount('audit_logs', 0);
    }

    /**
     * @return array<string, array{Closure(User, User): void, string}>
     */
    public static function invalidCalls(): array
    {
        return [
            'super admin creation from the web' => [
                fn (User $administrator, User $student) => AuditLog::record(AuditAction::SuperAdminCreated, $administrator, $student, ['initial' => true]),
                'The [super_admin.created] action cannot be recorded from the [web] source.',
            ],
            'lab action from a server command' => [
                fn (User $administrator, User $student) => AuditLog::record(AuditAction::LabDataReset, null, null),
                'The [lab.data_reset] action cannot be recorded from the [console] source.',
            ],
            'account action without a target' => [
                fn (User $administrator, User $student) => AuditLog::record(AuditAction::AccountPasswordChanged, $administrator, null),
                'The [account.password_changed] action requires a target account.',
            ],
            'lab action with a target' => [
                fn (User $administrator, User $student) => AuditLog::record(AuditAction::LabDataReset, $administrator, $student),
                'The [lab.data_reset] action has no target account.',
            ],
            'unsaved target account' => [
                fn (User $administrator, User $student) => AuditLog::record(AuditAction::AccountCreated, $administrator, User::factory()->make(), ['role' => 'student']),
                'Audit entries can only name saved accounts that have a display name.',
            ],
        ];
    }

    /**
     * @param  Closure(User, User): void  $call
     */
    #[DataProvider('invalidCalls')]
    public function test_invalid_actor_source_or_target_is_refused(Closure $call, string $message): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $this->assertThrows(fn () => DB::transaction(fn () => $call($administrator, $student)), LogicException::class, $message);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_an_entry_is_discarded_with_its_rolled_back_transaction(): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->assertThrows(function () use ($administrator): void {
            DB::transaction(function () use ($administrator): void {
                DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => false]);
                AuditLog::record(AuditAction::LabVulnerableModeChanged, $administrator, null, ['from' => true, 'to' => false]);

                throw new RuntimeException('The change failed after the entry was written.');
            });
        }, RuntimeException::class);

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertTrue((bool) DB::table('lab_control_settings')->value('vulnerable_mode_enabled'));
    }

    public function test_attributes_are_not_mass_assignable(): void
    {
        $this->assertThrows(fn () => new AuditLog(['action' => AuditAction::LabDataReset->value]), MassAssignmentException::class);
    }

    /**
     * Every way the application could write an entry without record().
     *
     * @return array<string, array{Closure(): mixed}>
     */
    public static function bypassAttempts(): array
    {
        return [
            'new model saved' => [fn () => (new AuditLog)->forceFill(['actor_source' => 'console', 'action' => 'lab.data_reset'])->save()],
            'force create' => [fn () => AuditLog::query()->forceCreate(['actor_source' => 'console', 'action' => 'lab.data_reset'])],
            'query insert' => [fn () => AuditLog::query()->insert(['actor_source' => 'console', 'action' => 'lab.data_reset'])],
            'query insert get id' => [fn () => AuditLog::query()->insertGetId(['actor_source' => 'console', 'action' => 'lab.data_reset'])],
            'query insert or ignore' => [fn () => AuditLog::query()->insertOrIgnore(['actor_source' => 'console', 'action' => 'lab.data_reset'])],
            'query upsert' => [fn () => AuditLog::query()->upsert([['id' => 1, 'actor_source' => 'console', 'action' => 'lab.data_reset']], ['id'])],
        ];
    }

    /**
     * @param  Closure(): mixed  $attempt
     */
    #[DataProvider('bypassAttempts')]
    public function test_entries_cannot_be_written_except_through_record(Closure $attempt): void
    {
        $this->assertThrows(fn () => DB::transaction($attempt), LogicException::class);

        $this->assertDatabaseCount('audit_logs', 0);
    }

    /**
     * Every way the application could change or remove an existing entry.
     *
     * @return array<string, array{Closure(AuditLog): mixed}>
     */
    public static function modificationAttempts(): array
    {
        return [
            'save a changed model' => [fn (AuditLog $entry) => $entry->forceFill(['actor_name' => 'Rewritten'])->save()],
            'delete the model' => [fn (AuditLog $entry) => $entry->delete()],
            'query update' => [fn (AuditLog $entry) => AuditLog::query()->whereKey($entry->id)->update(['actor_name' => 'Rewritten'])],
            'query increment' => [fn (AuditLog $entry) => AuditLog::query()->whereKey($entry->id)->increment('actor_user_id')],
            'query delete' => [fn (AuditLog $entry) => AuditLog::query()->whereKey($entry->id)->delete()],
            'destroy' => [fn (AuditLog $entry) => AuditLog::destroy($entry->id)],
            'truncate' => [fn (AuditLog $entry) => AuditLog::query()->truncate()],
        ];
    }

    /**
     * @param  Closure(AuditLog): mixed  $attempt
     */
    #[DataProvider('modificationAttempts')]
    public function test_existing_entries_cannot_be_changed_or_deleted(Closure $attempt): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Original Name']);
        $entry = $this->record(AuditAction::LabDataReset, $administrator, null);
        $before = DB::table('audit_logs')->sole();

        $this->assertThrows(fn () => DB::transaction(fn () => $attempt($entry)), LogicException::class);

        $this->assertEquals($before, DB::table('audit_logs')->sole());
    }

    public function test_an_account_named_in_the_audit_log_cannot_be_deleted(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->record(AuditAction::LabDataReset, $administrator, null);

        $this->assertThrows(fn () => DB::table('users')->where('id', $administrator->id)->delete(), QueryException::class);

        $this->assertModelExists($administrator);
    }
}
