<?php

namespace Tests\Feature\Console\Commands;

use App\Console\Commands\CreateSuperAdministrator;
use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Tests\TestCase;

/**
 * The sqliguard:create-super-admin command on the in-memory SQLite test
 * database. Its PostgreSQL locking and concurrency behaviour is covered by
 * SuperAdministratorProvisioningPostgresTest on the isolated sqliguard_test
 * database.
 */
class CreateSuperAdministratorTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string COMMAND = 'sqliguard:create-super-admin';

    private const string PASSWORD = 'Super-Lab-Pass-42!';

    private const string INITIAL_NOTICE = 'No Super Admin account exists yet. This creates the initial Super Admin account.';

    private const string EXISTING_NOTICE = 'A Super Admin account already exists.';

    private const string CONFIRM_ADDITIONAL = 'Create an additional Super Admin account?';

    private const string NOTHING_CREATED = 'No account was created.';

    private const string DECISION_CHANGED = 'The Super Admin accounts changed while this command was running. No account was created. Run the command again.';

    private const string DUPLICATE_EMAIL = 'An account with this email address already exists. No account was created.';

    /**
     * Answers the account prompts; with no Super Admin present the command
     * asks no confirmation first.
     */
    private function createSuperAdministrator(
        string $name = 'Grace Owner',
        string $email = 'grace@example.test',
        string $password = self::PASSWORD,
        ?string $confirmation = null,
    ): PendingCommand {
        return $this->artisan(self::COMMAND)
            ->expectsQuestion('Name', $name)
            ->expectsQuestion('Email address', $email)
            ->expectsQuestion('Password (input is hidden)', $password)
            ->expectsQuestion('Confirm password', $confirmation ?? $password);
    }

    /**
     * Runs the command on a console that records every question it asks and
     * answers it from $answers by its text. A missing or null answer is
     * pressing Enter: the question's own default.
     *
     * @param  array<string, string|bool|null>  $answers
     * @return array{exitCode: int, output: string, questions: array<string, Question>}
     */
    private function runRecordingQuestions(array $answers): array
    {
        $buffer = new BufferedOutput;
        $questions = [];

        $console = Mockery::mock(OutputStyle::class, [new ArrayInput([]), $buffer])->makePartial();
        $console->shouldReceive('askQuestion')->andReturnUsing(
            function (Question $question) use ($answers, &$questions): mixed {
                $questions[$question->getQuestion()] = $question;

                return $answers[$question->getQuestion()] ?? $question->getDefault();
            },
        );
        $this->app->bind(OutputStyle::class, fn () => $console);

        $exitCode = Artisan::call(self::COMMAND);

        return ['exitCode' => $exitCode, 'output' => $buffer->fetch(), 'questions' => $questions];
    }

    private function superAdministrators(): int
    {
        return User::query()->where('role', Role::SuperAdministrator)->count();
    }

    public function test_creates_the_initial_super_admin_without_asking_for_confirmation(): void
    {
        $this->createSuperAdministrator(email: ' Grace@Example.TEST ')
            ->expectsOutput(self::INITIAL_NOTICE)
            ->expectsOutput('Super Admin account created for grace@example.test.')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $superAdministrator = User::query()->where('email', 'grace@example.test')->sole();
        $this->assertSame('Grace Owner', $superAdministrator->name);
        $this->assertSame(Role::SuperAdministrator, $superAdministrator->role);
        $this->assertTrue($superAdministrator->is_active);
        $this->assertSame('bcrypt', Hash::info($superAdministrator->password)['algoName']);
        $this->assertTrue(Hash::check(self::PASSWORD, $superAdministrator->password));
    }

    public function test_administrator_and_student_accounts_do_not_make_the_first_super_admin_additional(): void
    {
        User::factory()->administrator()->create();
        User::factory()->create();

        $this->createSuperAdministrator()
            ->expectsOutput(self::INITIAL_NOTICE)
            ->assertSuccessful();

        $this->assertSame(['initial' => true], AuditLog::query()->sole()->details);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function existingSuperAdministratorStatuses(): array
    {
        return [
            'an active Super Admin' => [true],
            'an inactive Super Admin' => [false],
        ];
    }

    #[DataProvider('existingSuperAdministratorStatuses')]
    public function test_creates_an_additional_super_admin_after_confirmation(bool $existingIsActive): void
    {
        User::factory()->superAdministrator()->create(['is_active' => $existingIsActive]);

        $this->artisan(self::COMMAND)
            ->expectsOutput(self::EXISTING_NOTICE)
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'yes')
            ->expectsQuestion('Name', 'Backup Owner')
            ->expectsQuestion('Email address', 'backup@example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutput('Super Admin account created for backup@example.test.')
            ->assertSuccessful();

        $backup = User::query()->where('email', 'backup@example.test')->sole();
        $this->assertSame(Role::SuperAdministrator, $backup->role);
        $this->assertTrue($backup->is_active);
        $this->assertSame(2, $this->superAdministrators());
        $this->assertSame(['initial' => false], AuditLog::query()->sole()->details);
    }

    public function test_declining_the_additional_super_admin_creates_nothing_and_asks_nothing_else(): void
    {
        User::factory()->superAdministrator()->create();

        $this->artisan(self::COMMAND)
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'no')
            ->expectsOutput(self::NOTHING_CREATED)
            ->assertSuccessful();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_the_additional_super_admin_confirmation_defaults_to_no(): void
    {
        User::factory()->superAdministrator()->create();

        $run = $this->runRecordingQuestions([]);

        $confirmation = $run['questions'][self::CONFIRM_ADDITIONAL];
        $this->assertInstanceOf(ConfirmationQuestion::class, $confirmation);
        $this->assertFalse($confirmation->getDefault());
        $this->assertSame([self::CONFIRM_ADDITIONAL], array_keys($run['questions']));
        $this->assertStringContainsString(self::NOTHING_CREATED, $run['output']);
        $this->assertSame(CreateSuperAdministrator::SUCCESS, $run['exitCode']);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_the_password_and_its_confirmation_are_read_with_hidden_input(): void
    {
        $run = $this->runRecordingQuestions([
            'Name' => 'Grace Owner',
            'Email address' => 'grace@example.test',
            'Password (input is hidden)' => self::PASSWORD,
            'Confirm password' => self::PASSWORD,
        ]);

        $this->assertSame(CreateSuperAdministrator::SUCCESS, $run['exitCode']);
        $this->assertFalse($run['questions']['Name']->isHidden());
        $this->assertFalse($run['questions']['Email address']->isHidden());
        $this->assertTrue($run['questions']['Password (input is hidden)']->isHidden());
        $this->assertTrue($run['questions']['Confirm password']->isHidden());

        $hash = User::query()->sole()->password;
        $this->assertStringNotContainsString(self::PASSWORD, $run['output']);
        $this->assertStringNotContainsString($hash, $run['output']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidAccountDetails(): array
    {
        return [
            'missing name' => ['   ', 'grace@example.test', 'The name field is required.'],
            'name too long' => [str_repeat('n', 256), 'grace@example.test', 'The name field must not be greater than 255 characters.'],
            'missing email' => ['Grace Owner', '  ', 'The email field is required.'],
            'malformed email' => ['Grace Owner', 'not-an-email', 'The email field must be a valid email address.'],
            'email too long' => ['Grace Owner', str_repeat('e', 244).'@example.test', 'The email field must not be greater than 255 characters.'],
        ];
    }

    #[DataProvider('invalidAccountDetails')]
    public function test_rejects_invalid_account_details(string $name, string $email, string $message): void
    {
        $this->createSuperAdministrator($name, $email)
            ->expectsOutput($message)
            ->expectsOutput(self::NOTHING_CREATED)
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_rejects_an_email_that_already_has_an_account_in_any_letter_case(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);

        $this->createSuperAdministrator(email: 'Taken@Example.TEST')
            ->expectsOutput('The email has already been taken.')
            ->expectsOutput(self::NOTHING_CREATED)
            ->assertFailed();

        $this->assertSame(0, $this->superAdministrators());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_rejects_a_password_confirmation_that_does_not_match(): void
    {
        $this->createSuperAdministrator(confirmation: 'Different-Pass-42!')
            ->expectsOutput('The password field confirmation does not match.')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    /**
     * Each requirement of the application password policy (Password::defaults()).
     *
     * @return array<string, array{string, string}>
     */
    public static function passwordsOutsideThePolicy(): array
    {
        return [
            'too short' => ['Ab1!short', 'The password field must be at least 12 characters.'],
            'too long' => [str_repeat('Aa1!', 19), 'The password field must not be greater than 72 characters.'],
            'no letters' => ['1234567890!@#$', 'The password field must contain at least one letter.'],
            'single case' => ['lowercase-only-42!', 'The password field must contain at least one uppercase and one lowercase letter.'],
            'no number' => ['No-Numbers-Here!', 'The password field must contain at least one number.'],
            'no symbol' => ['NoSymbolsHere42', 'The password field must contain at least one symbol.'],
        ];
    }

    #[DataProvider('passwordsOutsideThePolicy')]
    public function test_rejects_a_password_outside_the_application_policy_without_echoing_it(string $password, string $message): void
    {
        $this->createSuperAdministrator(password: $password)
            ->expectsOutput($message)
            ->doesntExpectOutputToContain($password)
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_refuses_to_run_without_interaction(): void
    {
        $this->artisan(self::COMMAND, ['--no-interaction' => true])
            ->expectsOutput('This command prompts for a password and must be run interactively.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    /**
     * @return array<string, array{array<string, string>, class-string}>
     */
    public static function accountDetailsOnTheCommandLine(): array
    {
        return [
            'name argument' => [['name' => 'Grace Owner'], InvalidArgumentException::class],
            'email option' => [['--email' => 'grace@example.test'], InvalidOptionException::class],
            'password option' => [['--password' => self::PASSWORD], InvalidOptionException::class],
            'role option' => [['--role' => 'super_administrator'], InvalidOptionException::class],
        ];
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  class-string  $exception
     */
    #[DataProvider('accountDetailsOnTheCommandLine')]
    public function test_account_details_cannot_be_passed_on_the_command_line(array $parameters, string $exception): void
    {
        $this->assertThrows(fn () => Artisan::call(self::COMMAND, $parameters), $exception);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_creation_is_audited_as_a_server_command_without_secrets(): void
    {
        $this->createSuperAdministrator()->assertSuccessful();

        $superAdministrator = User::query()->sole();
        $entry = AuditLog::query()->sole();
        $this->assertSame(AuditAction::SuperAdminCreated, $entry->action);
        $this->assertSame(AuditActorSource::Console, $entry->actor_source);
        $this->assertNull($entry->actor_user_id);
        $this->assertNull($entry->actor_name);
        $this->assertSame($superAdministrator->id, $entry->target_user_id);
        $this->assertSame('Grace Owner', $entry->target_name);
        $this->assertSame(['initial' => true], $entry->details);

        $raw = json_encode(DB::table('audit_logs')->sole());
        foreach (['grace@example.test', self::PASSWORD, $superAdministrator->password] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    public function test_runs_that_create_nothing_write_no_audit_entry(): void
    {
        $this->artisan(self::COMMAND, ['--no-interaction' => true])->assertFailed();
        $this->createSuperAdministrator(password: 'qwertyzz')->assertFailed();

        User::factory()->superAdministrator()->create(['email' => 'taken@example.test']);
        $this->artisan(self::COMMAND)
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'no')
            ->assertSuccessful();
        $this->artisan(self::COMMAND)
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'yes')
            ->expectsQuestion('Name', 'Duplicate')
            ->expectsQuestion('Email address', 'taken@example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertFailed();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    /**
     * Runs $change once, right after the command's email uniqueness check:
     * after its initial/additional decision and before its transaction.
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

    public function test_an_initial_decision_made_stale_by_another_super_admin_creates_nothing(): void
    {
        $this->afterTheEmailCheck(fn () => User::factory()->superAdministrator()->create(['name' => 'Other Operator']));

        $this->createSuperAdministrator()
            ->expectsOutput(self::INITIAL_NOTICE)
            ->expectsOutput(self::DECISION_CHANGED)
            ->assertFailed();

        $this->assertSame(['Other Operator'], User::query()->pluck('name')->all());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_an_additional_decision_made_stale_by_a_removed_super_admin_creates_nothing(): void
    {
        $existing = User::factory()->superAdministrator()->create();
        $this->afterTheEmailCheck(fn () => DB::table('users')->where('id', $existing->id)->delete());

        $this->artisan(self::COMMAND)
            ->expectsConfirmation(self::CONFIRM_ADDITIONAL, 'yes')
            ->expectsQuestion('Name', 'Backup Owner')
            ->expectsQuestion('Email address', 'backup@example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutput(self::DECISION_CHANGED)
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_an_email_taken_between_validation_and_saving_leaves_no_account_and_no_entry(): void
    {
        // Another operator saves the same email after this command's
        // uniqueness check passed (a race on the unique index).
        $this->afterTheEmailCheck(fn () => User::factory()->create(['name' => 'Other Operator', 'email' => 'race@example.test']));

        $this->createSuperAdministrator(email: 'race@example.test')
            ->expectsOutput(self::DUPLICATE_EMAIL)
            ->assertFailed();

        $this->assertSame(['Other Operator'], User::query()->pluck('name')->all());
        $this->assertSame(0, $this->superAdministrators());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_when_the_audit_entry_cannot_be_written_no_account_is_created_and_nothing_sensitive_is_shown(): void
    {
        Exceptions::fake();
        Schema::drop('audit_logs');

        $this->createSuperAdministrator()
            ->expectsOutputToContain('prevented the account from being saved. No account was created.')
            ->doesntExpectOutputToContain('insert into')
            ->doesntExpectOutputToContain('$2y$')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'grace@example.test']);
        Exceptions::assertNothingReported();
    }

    public function test_no_web_route_provisions_super_admin_accounts(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsStringIgnoringCase('super', $route->uri());
            $this->assertStringNotContainsString(CreateSuperAdministrator::class, $route->getActionName());
        }
    }
}
