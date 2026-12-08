<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PASSWORD = 'Valid-Lab-Pass-42!';

    private const string LAST_ADMINISTRATOR_MESSAGE = 'At least one active administrator must remain. Activate or promote another administrator first.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * @return array<string, mixed>
     */
    private function newAccountPayload(array $overrides = []): array
    {
        return [
            'name' => 'Grace Tester',
            'email' => 'grace@example.test',
            'role' => Role::Student->value,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            ...$overrides,
        ];
    }

    public function test_account_list_shows_accounts_without_password_hashes(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Listed Student']);

        $response = $this->actingAs($administrator)->get(route('admin.users.index'));

        $response->assertOk()
            ->assertSee('Listed Student')
            ->assertSee($student->email)
            ->assertDontSee($student->password)
            ->assertDontSee($administrator->password);
    }

    public function test_account_list_escapes_user_supplied_names(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->create(['name' => '<script>alert("x")</script>']);

        $response = $this->actingAs($administrator)->get(route('admin.users.index'));

        $response->assertOk()
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert("x")</script>', false);
    }

    /**
     * The roles each account-managing role may create.
     *
     * @return array<string, array{Role, Role}>
     */
    public static function creatableRoles(): array
    {
        return [
            'administrator creates a student' => [Role::Administrator, Role::Student],
            'super admin creates an administrator' => [Role::SuperAdministrator, Role::Administrator],
            'super admin creates a student' => [Role::SuperAdministrator, Role::Student],
        ];
    }

    #[DataProvider('creatableRoles')]
    public function test_creates_an_active_account_with_an_assignable_role_and_a_hashed_password(Role $actorRole, Role $role): void
    {
        $actor = User::factory()->create(['role' => $actorRole]);

        $response = $this->actingAs($actor)
            ->post(route('admin.users.store'), $this->newAccountPayload(['role' => $role->value]));

        $response->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', 'Account created for grace@example.test.');
        $created = User::query()->where('email', 'grace@example.test')->sole();
        $this->assertSame($role, $created->role);
        $this->assertTrue($created->is_active);
        $this->assertNotSame(self::PASSWORD, $created->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $created->password));
    }

    public function test_duplicate_email_is_rejected_regardless_of_case(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->create(['email' => 'grace@example.test']);

        $response = $this->actingAs($administrator)
            ->post(route('admin.users.store'), $this->newAccountPayload(['email' => 'Grace@Example.TEST']));

        $response->assertSessionHasErrors(['email' => 'The email has already been taken.']);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_weak_password_is_rejected(): void
    {
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)->post(
            route('admin.users.store'),
            $this->newAccountPayload(['password' => 'short', 'password_confirmation' => 'short']),
        );

        $response->assertSessionHasErrors(['password' => 'The password field must be at least 12 characters.']);
        $this->assertDatabaseMissing('users', ['email' => 'grace@example.test']);
    }

    public function test_unknown_role_is_rejected(): void
    {
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)
            ->post(route('admin.users.store'), $this->newAccountPayload(['role' => 'superuser']));

        $response->assertSessionHasErrors(['role' => 'The selected role is invalid.']);
        $this->assertDatabaseMissing('users', ['email' => 'grace@example.test']);
    }

    public function test_forged_super_admin_role_on_create_is_rejected(): void
    {
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)->postJson(
            route('admin.users.store'),
            $this->newAccountPayload(['role' => Role::SuperAdministrator->value]),
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['role' => 'The selected role is invalid.']);
        $this->assertDatabaseMissing('users', ['email' => 'grace@example.test']);
        $this->assertSame(0, User::query()->where('role', Role::SuperAdministrator)->count());
    }

    /**
     * Every account each managing role may edit.
     *
     * @return array<string, array{Role, string}>
     */
    public static function forgedUpdateTargets(): array
    {
        return [
            'administrator on a student' => [Role::Administrator, 'student'],
            'administrator on own account' => [Role::Administrator, 'self'],
            'super admin on an administrator' => [Role::SuperAdministrator, 'administrator'],
            'super admin on a student' => [Role::SuperAdministrator, 'student'],
            'super admin on own account' => [Role::SuperAdministrator, 'self'],
        ];
    }

    #[DataProvider('forgedUpdateTargets')]
    public function test_forged_super_admin_role_on_update_is_rejected(Role $actorRole, string $targetKind): void
    {
        $actor = User::factory()->create(['role' => $actorRole]);
        User::factory()->administrator()->create();
        $target = match ($targetKind) {
            'administrator' => User::factory()->administrator()->create(),
            'student' => User::factory()->create(),
            'self' => $actor,
        };
        $originalRole = $target->role;

        $response = $this->actingAs($actor)->putJson(route('admin.users.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'role' => Role::SuperAdministrator->value,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['role' => 'The selected role is invalid.']);
        $this->assertSame($originalRole, $target->refresh()->role);
        $this->assertSame($actorRole === Role::SuperAdministrator ? 1 : 0, User::query()->where('role', Role::SuperAdministrator)->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roleForms(): array
    {
        return [
            'create form' => ['admin.users.create'],
            'edit form' => ['admin.users.edit'],
        ];
    }

    #[DataProvider('roleForms')]
    public function test_administrator_role_dropdown_offers_only_student(string $routeName): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $response = $this->actingAs($administrator)->get(route($routeName, ['user' => $student]));

        $response->assertOk()
            ->assertSee('value="student"', false)
            ->assertDontSee('value="administrator"', false)
            ->assertDontSee('value="super_administrator"', false)
            ->assertDontSee('Super Admin');
    }

    #[DataProvider('roleForms')]
    public function test_super_admin_role_dropdown_offers_administrator_and_student_but_never_super_admin(string $routeName): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $student = User::factory()->create();

        $response = $this->actingAs($superAdministrator)->get(route($routeName, ['user' => $student]));

        $response->assertOk()
            ->assertSee('value="administrator"', false)
            ->assertSee('value="student"', false)
            ->assertDontSee('value="super_administrator"', false);
    }

    /**
     * Requests an administrator could send against a Super Admin account.
     *
     * @return array<string, array{string, string}>
     */
    public static function superAdministratorTargetRequests(): array
    {
        return [
            'edit form' => ['get', 'admin.users.edit'],
            'edit' => ['put', 'admin.users.update'],
            'activate' => ['patch', 'admin.users.activate'],
            'deactivate' => ['patch', 'admin.users.deactivate'],
        ];
    }

    #[DataProvider('superAdministratorTargetRequests')]
    public function test_administrator_cannot_manage_a_super_admin_account(string $method, string $routeName): void
    {
        $administrator = User::factory()->administrator()->create();
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Untouched']);
        $originalHash = $superAdministrator->password;

        $response = $this->actingAs($administrator)->call(
            strtoupper($method),
            route($routeName, $superAdministrator),
            $this->newAccountPayload(['role' => Role::Student->value]),
        );

        $response->assertForbidden();
        $superAdministrator->refresh();
        $this->assertSame('Untouched', $superAdministrator->name);
        $this->assertSame(Role::SuperAdministrator, $superAdministrator->role);
        $this->assertTrue($superAdministrator->is_active);
        $this->assertSame($originalHash, $superAdministrator->password);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function roleAssigningRequests(): array
    {
        return [
            'create' => ['post', 'admin.users.store'],
            'edit' => ['put', 'admin.users.update'],
        ];
    }

    #[DataProvider('roleAssigningRequests')]
    public function test_super_admin_cannot_assign_the_super_admin_role(string $method, string $routeName): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $target = User::factory()->inactive()->create(['name' => 'Untouched']);

        $response = $this->actingAs($superAdministrator)->{$method}(
            route($routeName, ['user' => $target]),
            $this->newAccountPayload(['role' => Role::SuperAdministrator->value]),
        );

        $response->assertSessionHasErrors(['role' => 'The selected role is invalid.']);
        $this->assertDatabaseCount('users', 2);
        $target->refresh();
        $this->assertSame('Untouched', $target->name);
        $this->assertSame(Role::Student, $target->role);
        $this->assertFalse($target->is_active);
    }

    public function test_administrator_edits_name_and_email_of_a_student(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $response = $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => 'Renamed Tester',
            'email' => 'renamed@example.test',
            'role' => Role::Student->value,
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $student->refresh();
        $this->assertSame('Renamed Tester', $student->name);
        $this->assertSame('renamed@example.test', $student->email);
        $this->assertSame(Role::Student, $student->role);
    }

    public function test_administrator_cannot_promote_a_student_to_administrator(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $response = $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => $student->name,
            'email' => $student->email,
            'role' => Role::Administrator->value,
        ]);

        $response->assertSessionHasErrors(['role' => 'The selected role is invalid.']);
        $this->assertSame(Role::Student, $student->refresh()->role);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_administrator_cannot_create_an_administrator(): void
    {
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)
            ->post(route('admin.users.store'), $this->newAccountPayload(['role' => Role::Administrator->value]));

        $response->assertSessionHasErrors(['role' => 'The selected role is invalid.']);
        $this->assertDatabaseMissing('users', ['email' => 'grace@example.test']);
    }

    public function test_administrator_sets_a_new_hashed_password_for_another_account(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => $student->name,
            'email' => $student->email,
            'role' => Role::Student->value,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ]);

        $this->assertTrue(Hash::check('New-Lab-Pass-77?', $student->refresh()->password));
    }

    public function test_blank_password_on_edit_keeps_the_current_password(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();
        $originalHash = $student->password;

        $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => 'Still Same Password',
            'email' => $student->email,
            'role' => Role::Student->value,
            'password' => '',
            'password_confirmation' => '',
        ]);

        $this->assertSame($originalHash, $student->refresh()->password);
    }

    public function test_edit_form_for_own_account_does_not_offer_the_role_or_expose_the_hash(): void
    {
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)->get(route('admin.users.edit', $administrator));

        $response->assertOk()
            ->assertSee('You cannot change your own role.')
            ->assertDontSee('name="role"', false)
            ->assertDontSee($administrator->password);
    }

    public function test_administrator_cannot_change_their_own_role(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)->put(route('admin.users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'role' => Role::Student->value,
        ]);

        $response->assertSessionHasErrors(['role' => 'You cannot change your own role.']);
        $this->assertSame(Role::Administrator, $administrator->refresh()->role);
    }

    public function test_last_active_administrator_cannot_be_demoted(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->administrator()->inactive()->create();

        $response = $this->actingAs($administrator)->put(route('admin.users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'role' => Role::Student->value,
        ]);

        $response->assertSessionHasErrors(['role' => self::LAST_ADMINISTRATOR_MESSAGE]);
        $this->assertSame(Role::Administrator, $administrator->refresh()->role);
    }

    public function test_super_admin_can_demote_an_administrator_while_another_remains(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        User::factory()->administrator()->create();
        $otherAdministrator = User::factory()->administrator()->create();

        $this->actingAs($superAdministrator)->put(route('admin.users.update', $otherAdministrator), [
            'name' => $otherAdministrator->name,
            'email' => $otherAdministrator->email,
            'role' => Role::Student->value,
        ]);

        $this->assertSame(Role::Student, $otherAdministrator->refresh()->role);
    }

    public function test_administrator_changing_their_own_password_stays_logged_in(): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->actingAs($administrator)->put(route('admin.users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ]);
        $response = $this->get(route('admin.users.index'));

        $response->assertOk();
        $this->assertAuthenticatedAs($administrator);
    }

    public function test_administrator_deactivates_an_account(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $response = $this->actingAs($administrator)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.deactivate', $student));

        $response->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', "Account deactivated for {$student->email}.");
        $this->assertFalse($student->refresh()->is_active);
    }

    public function test_administrator_activates_an_account(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->inactive()->create();

        $response = $this->actingAs($administrator)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.activate', $student));

        $response->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', "Account activated for {$student->email}.");
        $this->assertTrue($student->refresh()->is_active);
    }

    public function test_administrator_cannot_deactivate_their_own_account(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)->patch(route('admin.users.deactivate', $administrator));

        $response->assertSessionHasErrors(['account' => 'You cannot deactivate your own account.']);
        $this->assertTrue($administrator->refresh()->is_active);
    }

    public function test_last_active_administrator_cannot_be_deactivated(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->administrator()->inactive()->create();

        $response = $this->actingAs($administrator)->patch(route('admin.users.deactivate', $administrator));

        $response->assertSessionHasErrors(['account' => self::LAST_ADMINISTRATOR_MESSAGE]);
        $this->assertTrue($administrator->refresh()->is_active);
    }

    public function test_super_admin_can_deactivate_an_administrator_while_another_remains(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        User::factory()->administrator()->create();
        $otherAdministrator = User::factory()->administrator()->create();

        $this->actingAs($superAdministrator)->patch(route('admin.users.deactivate', $otherAdministrator));

        $this->assertFalse($otherAdministrator->refresh()->is_active);
    }

    /**
     * State-changing account-management requests.
     *
     * @return array<string, array{string, string}>
     */
    public static function managementRequests(): array
    {
        return [
            'create' => ['post', 'admin.users.store'],
            'edit' => ['put', 'admin.users.update'],
            'activate' => ['patch', 'admin.users.activate'],
            'deactivate' => ['patch', 'admin.users.deactivate'],
        ];
    }

    #[DataProvider('managementRequests')]
    public function test_student_cannot_manage_accounts(string $method, string $routeName): void
    {
        $student = User::factory()->create();
        $target = User::factory()->inactive()->create(['name' => 'Untouched']);

        $response = $this->actingAs($student)->{$method}(
            route($routeName, ['user' => $target]),
            $this->newAccountPayload(['role' => Role::Administrator->value]),
        );

        $response->assertForbidden();
        $this->assertDatabaseCount('users', 2);
        $target->refresh();
        $this->assertSame('Untouched', $target->name);
        $this->assertSame(Role::Student, $target->role);
        $this->assertFalse($target->is_active);
        $this->assertSame(Role::Student, $student->refresh()->role);
    }

    public function test_guest_cannot_create_an_account(): void
    {
        $response = $this->post(route('admin.users.store'), $this->newAccountPayload());

        $response->assertRedirect(route('login'));
        $this->assertDatabaseCount('users', 0);
    }

    /**
     * Makes the in-memory test database refuse audit entries for one action
     * (an SQLite trigger), so the request's audit write fails there.
     */
    private function refuseAuditEntriesFor(AuditAction $action): void
    {
        DB::statement("CREATE TRIGGER refuse_audit_entry BEFORE INSERT ON audit_logs WHEN NEW.action = '{$action->value}' BEGIN SELECT RAISE(ABORT, 'audit entry refused'); END");
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function updatePayload(User $user, array $overrides = []): array
    {
        return ['name' => $user->name, 'email' => $user->email, 'role' => $user->role->value, ...$overrides];
    }

    /**
     * @return list<AuditLog>
     */
    private function auditEntries(): array
    {
        return AuditLog::query()->orderBy('id')->get()->all();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function assertWebEntry(AuditLog $entry, AuditAction $action, User $actor, User $target, array $details, ?string $actorName = null, ?string $targetName = null): void
    {
        $this->assertSame($action, $entry->action);
        $this->assertSame(AuditActorSource::Web, $entry->actor_source);
        $this->assertSame($actor->id, $entry->actor_user_id);
        $this->assertSame($actorName ?? $actor->name, $entry->actor_name);
        $this->assertSame($target->id, $entry->target_user_id);
        $this->assertSame($targetName ?? $target->name, $entry->target_name);
        $this->assertSame($details, $entry->details);
    }

    #[DataProvider('creatableRoles')]
    public function test_creating_an_account_records_account_created_with_its_role(Role $actorRole, Role $role): void
    {
        $administrator = User::factory()->create(['role' => $actorRole, 'name' => 'Ada Admin']);

        $this->actingAs($administrator)
            ->post(route('admin.users.store'), $this->newAccountPayload(['role' => $role->value]))
            ->assertRedirect(route('admin.users.index'));

        $account = User::query()->where('email', 'grace@example.test')->sole();
        [$entry] = $this->auditEntries();
        $this->assertCount(1, $this->auditEntries());
        $this->assertWebEntry($entry, AuditAction::AccountCreated, $administrator, $account, ['role' => $role->value], 'Ada Admin', 'Grace Tester');
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function profileChanges(): array
    {
        return [
            'name' => [['name' => 'Renamed Tester'], ['name']],
            'email' => [['email' => 'renamed@example.test'], ['email']],
            'name and email' => [['name' => 'Renamed Tester', 'email' => 'renamed@example.test'], ['name', 'email']],
        ];
    }

    /**
     * @param  array<string, string>  $changes
     * @param  list<string>  $fieldsChanged
     */
    #[DataProvider('profileChanges')]
    public function test_changing_the_name_or_email_records_only_the_changed_field_names(array $changes, array $fieldsChanged): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester', 'email' => 'grace@example.test']);

        $this->actingAs($administrator)->put(route('admin.users.update', $student), $this->updatePayload($student, $changes));

        $entries = $this->auditEntries();
        $this->assertCount(1, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountUpdated, $administrator, $student->refresh(), ['fields_changed' => $fieldsChanged]);
    }

    public function test_entering_a_new_password_records_only_a_password_change_without_details(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();

        $this->actingAs($administrator)->put(route('admin.users.update', $student), $this->updatePayload($student, [
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ]));

        $entries = $this->auditEntries();
        $this->assertCount(1, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountPasswordChanged, $administrator, $student, []);
    }

    /**
     * @return array<string, array{Role, Role}>
     */
    public static function roleChanges(): array
    {
        return [
            'promotion' => [Role::Student, Role::Administrator],
            'demotion' => [Role::Administrator, Role::Student],
        ];
    }

    #[DataProvider('roleChanges')]
    public function test_changing_the_role_records_the_previous_and_new_role(Role $from, Role $to): void
    {
        $administrator = User::factory()->superAdministrator()->create();
        User::factory()->administrator()->create();
        $account = User::factory()->create(['role' => $from]);

        $this->actingAs($administrator)->put(route('admin.users.update', $account), $this->updatePayload($account, ['role' => $to->value]));

        $this->assertSame($to, $account->refresh()->role);
        $entries = $this->auditEntries();
        $this->assertCount(1, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountRoleChanged, $administrator, $account, ['from_role' => $from->value, 'to_role' => $to->value]);
    }

    public function test_one_request_changing_details_password_and_role_records_each_change_once_in_order(): void
    {
        $administrator = User::factory()->superAdministrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester']);

        $this->actingAs($administrator)->put(route('admin.users.update', $student), [
            'name' => 'Renamed Tester',
            'email' => 'renamed@example.test',
            'role' => Role::Administrator->value,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ])->assertRedirect(route('admin.users.index'));

        $student->refresh();
        $entries = $this->auditEntries();
        $this->assertCount(3, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountUpdated, $administrator, $student, ['fields_changed' => ['name', 'email']], targetName: 'Renamed Tester');
        $this->assertWebEntry($entries[1], AuditAction::AccountPasswordChanged, $administrator, $student, [], targetName: 'Renamed Tester');
        $this->assertWebEntry($entries[2], AuditAction::AccountRoleChanged, $administrator, $student, ['from_role' => 'student', 'to_role' => 'administrator'], targetName: 'Renamed Tester');
    }

    public function test_an_update_that_changes_nothing_records_nothing(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['email' => 'grace@example.test']);
        $hash = $student->password;

        $this->actingAs($administrator)
            ->put(route('admin.users.update', $student), $this->updatePayload($student, ['email' => ' Grace@Example.TEST ', 'password' => '']))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();
        $this->actingAs($administrator)
            ->put(route('admin.users.update', $administrator), ['name' => $administrator->name, 'email' => $administrator->email])
            ->assertSessionHasNoErrors();

        $this->assertSame($hash, $student->refresh()->password);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_editing_your_own_account_records_you_as_actor_and_target_with_the_saved_name(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Ada Admin']);

        $this->actingAs($administrator)->put(route('admin.users.update', $administrator), [
            'name' => 'Ada Renamed',
            'email' => $administrator->email,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ]);

        $entries = $this->auditEntries();
        $this->assertCount(2, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountUpdated, $administrator, $administrator, ['fields_changed' => ['name']], 'Ada Renamed', 'Ada Renamed');
        $this->assertWebEntry($entries[1], AuditAction::AccountPasswordChanged, $administrator, $administrator, [], 'Ada Renamed', 'Ada Renamed');
    }

    /**
     * Status changes each managing role may make: [actor role, target role].
     *
     * @return array<string, array{Role, Role}>
     */
    public static function statusChanges(): array
    {
        return [
            'administrator on a student' => [Role::Administrator, Role::Student],
            'super admin on a student' => [Role::SuperAdministrator, Role::Student],
            'super admin on an administrator' => [Role::SuperAdministrator, Role::Administrator],
            'super admin on another super admin' => [Role::SuperAdministrator, Role::SuperAdministrator],
        ];
    }

    #[DataProvider('statusChanges')]
    public function test_activating_an_inactive_account_records_its_role(Role $actorRole, Role $role): void
    {
        $administrator = User::factory()->create(['role' => $actorRole]);
        User::factory()->administrator()->create();
        $account = User::factory()->inactive()->create(['role' => $role]);

        $this->actingAs($administrator)->patch(route('admin.users.activate', $account));

        $this->assertTrue($account->refresh()->is_active);
        $entries = $this->auditEntries();
        $this->assertCount(1, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountActivated, $administrator, $account, ['target_role' => $role->value]);
    }

    #[DataProvider('statusChanges')]
    public function test_deactivating_an_active_account_records_its_role(Role $actorRole, Role $role): void
    {
        $administrator = User::factory()->create(['role' => $actorRole]);
        User::factory()->administrator()->create();
        $account = User::factory()->create(['role' => $role]);

        $this->actingAs($administrator)->patch(route('admin.users.deactivate', $account));

        $this->assertFalse($account->refresh()->is_active);
        $entries = $this->auditEntries();
        $this->assertCount(1, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountDeactivated, $administrator, $account, ['target_role' => $role->value]);
    }

    public function test_activating_an_active_account_or_deactivating_an_inactive_one_changes_and_records_nothing(): void
    {
        $administrator = User::factory()->administrator()->create();
        $active = User::factory()->create();
        $inactive = User::factory()->inactive()->create();

        $this->actingAs($administrator)->from(route('admin.users.index'))
            ->patch(route('admin.users.activate', $active))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', "Account activated for {$active->email}.");
        $this->actingAs($administrator)->from(route('admin.users.index'))
            ->patch(route('admin.users.deactivate', $inactive))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', "Account deactivated for {$inactive->email}.");

        $this->assertTrue($active->refresh()->is_active);
        $this->assertFalse($inactive->refresh()->is_active);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_entries_keep_the_names_from_the_time_of_the_change(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Ada Admin']);
        $student = User::factory()->create(['name' => 'Grace Tester']);

        $this->actingAs($administrator)->patch(route('admin.users.deactivate', $student));
        $administrator->forceFill(['name' => 'Ada Later'])->save();
        $student->forceFill(['name' => 'Grace Later'])->save();

        $entry = AuditLog::query()->sole();
        $this->assertSame('Ada Admin', $entry->actor_name);
        $this->assertSame('Grace Tester', $entry->target_name);
    }

    /**
     * @return array<string, array{AuditAction}>
     */
    public static function accountAuditActions(): array
    {
        return [
            'account created' => [AuditAction::AccountCreated],
            'account updated' => [AuditAction::AccountUpdated],
            'password changed' => [AuditAction::AccountPasswordChanged],
            'role changed' => [AuditAction::AccountRoleChanged],
            'account activated' => [AuditAction::AccountActivated],
            'account deactivated' => [AuditAction::AccountDeactivated],
        ];
    }

    /**
     * Updates change name, email, password and role in one request, so a
     * failing later entry also rolls back the entries written before it.
     */
    #[DataProvider('accountAuditActions')]
    public function test_when_the_audit_entry_cannot_be_written_the_account_change_is_rolled_back(AuditAction $refusedAction): void
    {
        Exceptions::fake();
        $administrator = User::factory()->superAdministrator()->create();
        $student = User::factory()->create();
        $inactive = User::factory()->inactive()->create();
        $accountsBefore = DB::table('users')->orderBy('id')->get();
        $this->refuseAuditEntriesFor($refusedAction);
        $this->actingAs($administrator);

        $response = match ($refusedAction) {
            AuditAction::AccountCreated => $this->post(route('admin.users.store'), $this->newAccountPayload()),
            AuditAction::AccountActivated => $this->patch(route('admin.users.activate', $inactive)),
            AuditAction::AccountDeactivated => $this->patch(route('admin.users.deactivate', $student)),
            default => $this->put(route('admin.users.update', $student), [
                'name' => 'Renamed Tester',
                'email' => 'renamed@example.test',
                'role' => Role::Administrator->value,
                'password' => 'New-Lab-Pass-77?',
                'password_confirmation' => 'New-Lab-Pass-77?',
            ]),
        };

        $response->assertInternalServerError();
        $this->assertEquals($accountsBefore, DB::table('users')->orderBy('id')->get());
        $this->assertDatabaseCount('audit_logs', 0);
        Exceptions::assertReported(QueryException::class);
    }

    /**
     * Requests refused by authorization (`forbidden`) or validation
     * (`invalid`), or by the last-active-administrator rule.
     *
     * @return array<string, array{string, string}>
     */
    public static function refusedAccountRequests(): array
    {
        $expected = [
            'weak password on create' => 'invalid',
            'duplicate email on create' => 'invalid',
            'forged Super Admin role on create' => 'invalid',
            'forged Super Admin role on update' => 'invalid',
            'malformed email on update' => 'invalid',
            'own role change' => 'invalid',
            'own deactivation' => 'invalid',
            'last active administrator demoted' => 'last administrator',
            'last active administrator deactivated' => 'last administrator',
            'editing a Super Admin' => 'forbidden',
            'activating a Super Admin' => 'forbidden',
            'deactivating a Super Admin' => 'forbidden',
            'student creating an account' => 'forbidden',
            'student editing an account' => 'forbidden',
            'student activating an account' => 'forbidden',
            'student deactivating an account' => 'forbidden',
            'administrator creating an administrator' => 'invalid',
            'administrator promoting a student' => 'invalid',
            'administrator editing another administrator' => 'forbidden',
            'administrator activating an administrator' => 'forbidden',
            'administrator deactivating another administrator' => 'forbidden',
            'Super Admin editing another Super Admin' => 'forbidden',
            'Super Admin promoting an account to Super Admin' => 'invalid',
            'Super Admin changing their own role' => 'invalid',
            'Super Admin deactivating themselves' => 'invalid',
        ];

        $cases = [];

        foreach ($expected as $request => $outcome) {
            $cases[$request] = [$request, $outcome];
        }

        return $cases;
    }

    #[DataProvider('refusedAccountRequests')]
    public function test_refused_requests_change_nothing_and_record_nothing(string $request, string $outcome): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['email' => 'taken@example.test']);
        $inactive = User::factory()->inactive()->create();
        $superAdministrator = User::factory()->superAdministrator()->inactive()->create();
        $otherAdministrator = User::factory()->administrator()->inactive()->create();
        $activeSuperAdministrator = User::factory()->superAdministrator()->create();
        $accountsBefore = DB::table('users')->orderBy('id')->get();
        $promotion = $this->updatePayload($student, ['role' => Role::SuperAdministrator->value]);

        $response = match ($request) {
            'weak password on create' => $this->actingAs($administrator)->post(route('admin.users.store'), $this->newAccountPayload(['password' => 'qwerty', 'password_confirmation' => 'qwerty'])),
            'duplicate email on create' => $this->actingAs($administrator)->post(route('admin.users.store'), $this->newAccountPayload(['email' => 'Taken@Example.test'])),
            'forged Super Admin role on create' => $this->actingAs($administrator)->post(route('admin.users.store'), $this->newAccountPayload(['role' => Role::SuperAdministrator->value])),
            'forged Super Admin role on update' => $this->actingAs($administrator)->put(route('admin.users.update', $student), $promotion),
            'malformed email on update' => $this->actingAs($administrator)->put(route('admin.users.update', $student), $this->updatePayload($student, ['name' => 'Renamed', 'email' => 'not-an-email'])),
            'own role change' => $this->actingAs($administrator)->put(route('admin.users.update', $administrator), $this->updatePayload($administrator, ['role' => Role::Student->value])),
            'last active administrator demoted', 'last active administrator deactivated' => null,
            'own deactivation' => $this->actingAs($administrator)->patch(route('admin.users.deactivate', $administrator)),
            'editing a Super Admin' => $this->actingAs($administrator)->put(route('admin.users.update', $superAdministrator), $this->updatePayload($superAdministrator, ['name' => 'Renamed', 'role' => Role::Student->value])),
            'activating a Super Admin' => $this->actingAs($administrator)->patch(route('admin.users.activate', $superAdministrator)),
            'deactivating a Super Admin' => $this->actingAs(User::factory()->administrator()->create())->patch(route('admin.users.deactivate', User::factory()->superAdministrator()->create())),
            'student creating an account' => $this->actingAs($student)->post(route('admin.users.store'), $this->newAccountPayload()),
            'student editing an account' => $this->actingAs($student)->put(route('admin.users.update', $inactive), $this->updatePayload($inactive, ['name' => 'Renamed'])),
            'student activating an account' => $this->actingAs($student)->patch(route('admin.users.activate', $inactive)),
            'student deactivating an account' => $this->actingAs($student)->patch(route('admin.users.deactivate', $administrator)),
            'administrator creating an administrator' => $this->actingAs($administrator)->post(route('admin.users.store'), $this->newAccountPayload(['role' => Role::Administrator->value])),
            'administrator promoting a student' => $this->actingAs($administrator)->put(route('admin.users.update', $student), $this->updatePayload($student, ['role' => Role::Administrator->value])),
            'administrator editing another administrator' => $this->actingAs($administrator)->put(route('admin.users.update', $otherAdministrator), $this->updatePayload($otherAdministrator, ['name' => 'Renamed'])),
            'administrator activating an administrator' => $this->actingAs($administrator)->patch(route('admin.users.activate', $otherAdministrator)),
            'administrator deactivating another administrator' => $this->actingAs($administrator)->patch(route('admin.users.deactivate', $otherAdministrator)),
            'Super Admin editing another Super Admin' => $this->actingAs($activeSuperAdministrator)->put(route('admin.users.update', $superAdministrator), $this->updatePayload($superAdministrator, ['name' => 'Renamed'])),
            'Super Admin promoting an account to Super Admin' => $this->actingAs($activeSuperAdministrator)->put(route('admin.users.update', $student), $promotion),
            'Super Admin changing their own role' => $this->actingAs($activeSuperAdministrator)->put(route('admin.users.update', $activeSuperAdministrator), $this->updatePayload($activeSuperAdministrator, ['role' => Role::Administrator->value])),
            'Super Admin deactivating themselves' => $this->actingAs($activeSuperAdministrator)->patch(route('admin.users.deactivate', $activeSuperAdministrator)),
        };

        if ($response === null) {
            // The acting administrator is the only active administrator.
            $demoted = $request === 'last active administrator demoted';
            $response = $demoted
                ? $this->actingAs($administrator)->put(route('admin.users.update', $administrator), $this->updatePayload($administrator, ['role' => Role::Student->value]))
                : $this->actingAs($administrator)->patch(route('admin.users.deactivate', $administrator));
            $response->assertSessionHasErrors([($demoted ? 'role' : 'account') => self::LAST_ADMINISTRATOR_MESSAGE]);
        } elseif ($outcome === 'forbidden') {
            $response->assertForbidden();
        } else {
            $response->assertSessionHasErrors();
        }

        $this->assertEquals($accountsBefore->all(), DB::table('users')->orderBy('id')->get()->take($accountsBefore->count())->all());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_raw_entries_hold_no_email_password_hash_form_values_or_request_metadata(): void
    {
        $administrator = User::factory()->superAdministrator()->create(['email' => 'ada@example.test']);
        User::factory()->administrator()->create();
        $marker = 'FORM-MARKER-7f3a';
        $request = $this->actingAs($administrator)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->withHeader('User-Agent', 'AUDIT-UA-MARKER/1.0');

        $request->post(route('admin.users.store'), $this->newAccountPayload(['note' => $marker, 'is_active' => '0']));
        $account = User::query()->where('email', 'grace@example.test')->sole();
        $firstHash = $account->password;
        $request->put(route('admin.users.update', $account), [
            'name' => 'Renamed Tester',
            'email' => 'renamed@example.test',
            'role' => Role::Administrator->value,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
            'note' => $marker,
        ]);
        $request->patch(route('admin.users.deactivate', $account), ['note' => $marker]);
        $request->patch(route('admin.users.activate', $account), ['note' => $marker]);

        $entries = $this->auditEntries();
        $this->assertSame(
            ['account.created', 'account.updated', 'account.password_changed', 'account.role_changed', 'account.deactivated', 'account.activated'],
            array_map(fn (AuditLog $entry): string => $entry->action->value, $entries),
        );

        foreach ($entries as $entry) {
            $this->assertSame(array_keys($entry->action->allowedDetails()), array_keys($entry->details));
        }

        $raw = json_encode(DB::table('audit_logs')->get());
        foreach ([
            'ada@example.test', 'grace@example.test', 'renamed@example.test', '@example.test',
            self::PASSWORD, 'New-Lab-Pass-77?', $firstHash, $account->refresh()->password, '$2y$',
            $marker, '203.0.113.77', 'AUDIT-UA-MARKER',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    private const string LAST_SUPER_ADMINISTRATOR_MESSAGE = 'At least one active Super Admin must remain. Activate another Super Admin first.';

    public function test_administrators_see_student_accounts_and_their_own_but_super_admins_see_every_account(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Sam Super']);
        $administrator = User::factory()->administrator()->create(['name' => 'Ada Admin']);
        User::factory()->administrator()->create(['name' => 'Otto Admin']);
        User::factory()->create(['name' => 'Grace Student']);

        $this->actingAs($administrator)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee(['Ada Admin', 'Grace Student'])
            ->assertDontSee(['Otto Admin', 'Sam Super']);
        $this->actingAs($superAdministrator)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee(['Sam Super', 'Ada Admin', 'Otto Admin', 'Grace Student']);
    }

    public function test_administrator_cannot_open_another_administrators_edit_form(): void
    {
        $administrator = User::factory()->administrator()->create();
        $otherAdministrator = User::factory()->administrator()->create();

        $this->actingAs($administrator)->get(route('admin.users.edit', $otherAdministrator))->assertForbidden();
    }

    public function test_super_admin_edits_an_administrators_details_and_password(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $administrator = User::factory()->administrator()->create();

        $this->actingAs($superAdministrator)->put(route('admin.users.update', $administrator), [
            'name' => 'Renamed Admin',
            'email' => 'renamed@example.test',
            'role' => Role::Administrator->value,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ])->assertRedirect(route('admin.users.index'));

        $administrator->refresh();
        $this->assertSame(['Renamed Admin', 'renamed@example.test', Role::Administrator], [$administrator->name, $administrator->email, $administrator->role]);
        $this->assertTrue(Hash::check('New-Lab-Pass-77?', $administrator->password));
    }

    public function test_super_admin_edits_their_own_details_and_password_and_stays_logged_in(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();

        $this->actingAs($superAdministrator)->get(route('admin.users.edit', $superAdministrator))
            ->assertOk()
            ->assertSee('You cannot change your own role.');
        $this->put(route('admin.users.update', $superAdministrator), [
            'name' => 'Sam Renamed',
            'email' => $superAdministrator->email,
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ])->assertRedirect(route('admin.users.index'));

        $this->get(route('admin.users.index'))->assertOk();
        $this->assertAuthenticatedAs($superAdministrator);
        $superAdministrator->refresh();
        $this->assertSame('Sam Renamed', $superAdministrator->name);
        $this->assertSame(Role::SuperAdministrator, $superAdministrator->role);
        $this->assertTrue(Hash::check('New-Lab-Pass-77?', $superAdministrator->password));
    }

    public function test_super_admin_cannot_open_or_submit_another_super_admins_edit_form(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $otherSuperAdministrator = User::factory()->superAdministrator()->create(['name' => 'Untouched']);
        $hash = $otherSuperAdministrator->password;

        $this->actingAs($superAdministrator)->get(route('admin.users.edit', $otherSuperAdministrator))->assertForbidden();
        $this->actingAs($superAdministrator)->put(route('admin.users.update', $otherSuperAdministrator), [
            'name' => 'Renamed',
            'email' => 'renamed@example.test',
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ])->assertForbidden();

        $otherSuperAdministrator->refresh();
        $this->assertSame('Untouched', $otherSuperAdministrator->name);
        $this->assertSame($hash, $otherSuperAdministrator->password);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_account_list_offers_a_super_admin_status_buttons_but_no_edit_link_for_another_super_admin(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $otherSuperAdministrator = User::factory()->superAdministrator()->create();
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($superAdministrator)->get(route('admin.users.index'));

        $response->assertOk()
            ->assertDontSee(route('admin.users.edit', $otherSuperAdministrator))
            ->assertSee(route('admin.users.deactivate', $otherSuperAdministrator))
            ->assertSee(route('admin.users.edit', $administrator))
            ->assertSee(route('admin.users.deactivate', $administrator))
            ->assertSee(route('admin.users.edit', $superAdministrator))
            ->assertDontSee(route('admin.users.deactivate', $superAdministrator));
    }

    public function test_super_admin_cannot_deactivate_themselves_while_another_super_admin_is_active(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        User::factory()->superAdministrator()->create();

        $response = $this->actingAs($superAdministrator)->patch(route('admin.users.deactivate', $superAdministrator));

        $response->assertSessionHasErrors(['account' => 'You cannot deactivate your own account.']);
        $this->assertTrue($superAdministrator->refresh()->is_active);
    }

    public function test_last_active_super_admin_cannot_be_deactivated(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        User::factory()->superAdministrator()->inactive()->create();

        $response = $this->actingAs($superAdministrator)->patch(route('admin.users.deactivate', $superAdministrator));

        $response->assertSessionHasErrors(['account' => self::LAST_SUPER_ADMINISTRATOR_MESSAGE]);
        $this->assertTrue($superAdministrator->refresh()->is_active);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_last_active_super_admin_cannot_be_demoted(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();

        $response = $this->actingAs($superAdministrator)->put(route('admin.users.update', $superAdministrator), [
            'name' => $superAdministrator->name,
            'email' => $superAdministrator->email,
            'role' => Role::Administrator->value,
        ]);

        $response->assertSessionHasErrors(['role' => self::LAST_SUPER_ADMINISTRATOR_MESSAGE]);
        $this->assertSame(Role::SuperAdministrator, $superAdministrator->refresh()->role);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_super_admin_cannot_change_their_own_role_while_another_super_admin_is_active(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        User::factory()->superAdministrator()->create();

        $response = $this->actingAs($superAdministrator)->put(route('admin.users.update', $superAdministrator), [
            'name' => $superAdministrator->name,
            'email' => $superAdministrator->email,
            'role' => Role::Student->value,
        ]);

        $response->assertSessionHasErrors(['role' => 'You cannot change your own role.']);
        $this->assertSame(Role::SuperAdministrator, $superAdministrator->refresh()->role);
    }

    public function test_super_admin_deactivates_and_reactivates_another_super_admin(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Sam Super']);
        $otherSuperAdministrator = User::factory()->superAdministrator()->create(['name' => 'Sky Super']);

        $this->actingAs($superAdministrator)->patch(route('admin.users.deactivate', $otherSuperAdministrator))->assertSessionHasNoErrors();
        $this->assertFalse($otherSuperAdministrator->refresh()->is_active);
        $this->actingAs($superAdministrator)->patch(route('admin.users.activate', $otherSuperAdministrator))->assertSessionHasNoErrors();
        $this->assertTrue($otherSuperAdministrator->refresh()->is_active);

        $entries = $this->auditEntries();
        $this->assertCount(2, $entries);
        $this->assertWebEntry($entries[0], AuditAction::AccountDeactivated, $superAdministrator, $otherSuperAdministrator, ['target_role' => 'super_administrator']);
        $this->assertWebEntry($entries[1], AuditAction::AccountActivated, $superAdministrator, $otherSuperAdministrator, ['target_role' => 'super_administrator']);
    }

    /**
     * Runs $change once, right after the request has loaded $target for its
     * route and before its transaction locks the rows.
     */
    private function afterRouteBinding(User $target, callable $change): void
    {
        $changed = false;

        DB::listen(function (QueryExecuted $query) use ($target, $change, &$changed): void {
            if (! $changed && str_starts_with($query->sql, 'select * from "users" where "id" = ?')
                && ! str_contains($query->sql, 'in (')
                && (int) ($query->bindings[0] ?? 0) === $target->id) {
                $changed = true;
                $change();
            }
        });
    }

    /**
     * Requests an administrator may make on a Student account, none of which
     * submits a role (so only the re-check against the locked row stops them).
     *
     * @return array<string, array{string}>
     */
    public static function studentRequestsWithoutARole(): array
    {
        return [
            'edit' => ['edit'],
            'activate' => ['activate'],
            'deactivate' => ['deactivate'],
        ];
    }

    #[DataProvider('studentRequestsWithoutARole')]
    public function test_a_student_promoted_before_the_lock_can_no_longer_be_managed_by_an_administrator(string $request): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester', 'is_active' => $request !== 'activate']);
        $this->afterRouteBinding($student, fn () => DB::table('users')->where('id', $student->id)->update(['role' => 'administrator']));
        $this->actingAs($administrator);

        $response = match ($request) {
            'edit' => $this->put(route('admin.users.update', $student), ['name' => 'Renamed', 'email' => $student->email]),
            'activate' => $this->patch(route('admin.users.activate', $student)),
            'deactivate' => $this->patch(route('admin.users.deactivate', $student)),
        };

        $response->assertForbidden();
        $student->refresh();
        $this->assertSame('Grace Tester', $student->name);
        $this->assertSame($request !== 'activate', $student->is_active);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_an_actor_deactivated_before_the_lock_cannot_complete_the_change(): void
    {
        $administrator = User::factory()->administrator()->create();
        User::factory()->administrator()->create();
        $student = User::factory()->create();
        $this->afterRouteBinding($student, fn () => DB::table('users')->where('id', $administrator->id)->update(['is_active' => false]));

        $this->actingAs($administrator)->patch(route('admin.users.deactivate', $student))->assertForbidden();

        $this->assertTrue($student->refresh()->is_active);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    /**
     * Runs $change once, right after the request's email uniqueness check
     * passed and before its transaction.
     */
    private function afterTheEmailCheck(callable $change): void
    {
        $changed = false;

        DB::listen(function (QueryExecuted $query) use ($change, &$changed): void {
            if (! $changed && str_starts_with($query->sql, 'select count(*)') && str_contains($query->sql, 'from "users" where "email" = ?')) {
                $changed = true;
                $change();
            }
        });
    }

    public function test_an_email_taken_after_validation_returns_the_email_field_error_on_create(): void
    {
        Exceptions::fake();
        $administrator = User::factory()->administrator()->create();
        $this->afterTheEmailCheck(fn () => User::factory()->create(['name' => 'Other Operator', 'email' => 'grace@example.test']));

        $response = $this->actingAs($administrator)
            ->from(route('admin.users.create'))
            ->post(route('admin.users.store'), $this->newAccountPayload());

        $response->assertRedirect(route('admin.users.create'))
            ->assertSessionHasErrors(['email' => 'The email has already been taken.']);
        $this->assertSame(['Other Operator'], User::query()->where('email', 'grace@example.test')->pluck('name')->all());
        $this->assertDatabaseCount('audit_logs', 0);
        Exceptions::assertNothingReported();
    }

    public function test_an_email_taken_after_validation_returns_the_email_field_error_on_update(): void
    {
        Exceptions::fake();
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create(['name' => 'Grace Tester']);
        $this->afterTheEmailCheck(fn () => User::factory()->create(['email' => 'taken@example.test']));

        $response = $this->actingAs($administrator)->put(route('admin.users.update', $student), $this->updatePayload($student, [
            'name' => 'Renamed',
            'email' => 'taken@example.test',
            'password' => 'New-Lab-Pass-77?',
            'password_confirmation' => 'New-Lab-Pass-77?',
        ]));

        $response->assertSessionHasErrors(['email' => 'The email has already been taken.']);
        $this->assertSame('Grace Tester', $student->refresh()->name);
        $this->assertDatabaseCount('audit_logs', 0);
        Exceptions::assertNothingReported();
    }

    public function test_another_unique_violation_is_not_disguised_as_an_email_error(): void
    {
        Exceptions::fake();
        DB::statement('CREATE UNIQUE INDEX users_name_probe_unique ON users (name)');
        $administrator = User::factory()->administrator()->create();
        User::factory()->create(['name' => 'Grace Tester']);

        $response = $this->actingAs($administrator)->post(route('admin.users.store'), $this->newAccountPayload());

        $response->assertInternalServerError();
        $this->assertDatabaseMissing('users', ['email' => 'grace@example.test']);
        Exceptions::assertReported(UniqueConstraintViolationException::class);
    }
}
