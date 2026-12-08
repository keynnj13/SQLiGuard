<?php

namespace Tests\Feature\Console\Commands;

use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class CreateAdministratorTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PASSWORD = 'Admin-Lab-Pass-42!';

    private const string CONFIRM_ANOTHER = 'An active administrator already exists. Create another administrator account?';

    public function test_creates_an_active_administrator_with_a_hashed_password(): void
    {
        $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Ada Instructor')
            ->expectsQuestion('Email address', ' Ada@Example.TEST ')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutput('Administrator account created for ada@example.test.')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $administrator = User::query()->where('email', 'ada@example.test')->sole();
        $this->assertSame('Ada Instructor', $administrator->name);
        $this->assertSame(Role::Administrator, $administrator->role);
        $this->assertTrue($administrator->is_active);
        $this->assertNotSame(self::PASSWORD, $administrator->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $administrator->password));
    }

    public function test_asks_for_confirmation_and_creates_nothing_when_an_active_administrator_exists(): void
    {
        User::factory()->administrator()->create();

        $this->artisan('sqliguard:create-admin')
            ->expectsConfirmation(self::CONFIRM_ANOTHER, 'no')
            ->expectsOutput('No account was created.')
            ->assertSuccessful();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_rejects_an_email_that_already_has_an_account(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);

        $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Duplicate')
            ->expectsQuestion('Email address', 'Taken@Example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutput('The email has already been taken.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_rejects_a_weak_password_without_echoing_it(): void
    {
        $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Weak Password')
            ->expectsQuestion('Email address', 'weak@example.test')
            ->expectsQuestion('Password (input is hidden)', 'qwertyzz')
            ->expectsQuestion('Confirm password', 'qwertyzz')
            ->expectsOutput('The password field must be at least 12 characters.')
            ->doesntExpectOutputToContain('qwertyzz')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_rejects_a_password_confirmation_that_does_not_match(): void
    {
        $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Mismatch')
            ->expectsQuestion('Email address', 'mismatch@example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', 'Different-Pass-42!')
            ->expectsOutput('The password field confirmation does not match.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_refuses_to_run_without_interaction(): void
    {
        $this->artisan('sqliguard:create-admin', ['--no-interaction' => true])
            ->expectsOutput('This command prompts for a password and must be run interactively.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    private function createAdministrator(string $email = 'ada@example.test'): PendingCommand
    {
        return $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Ada Instructor')
            ->expectsQuestion('Email address', $email)
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD);
    }

    public function test_the_creation_is_audited_as_a_server_command_without_secrets(): void
    {
        $this->createAdministrator()->assertSuccessful();

        $administrator = User::query()->where('email', 'ada@example.test')->sole();
        $entry = AuditLog::query()->sole();
        $this->assertSame(AuditAction::AccountCreated, $entry->action);
        $this->assertSame(AuditActorSource::Console, $entry->actor_source);
        $this->assertNull($entry->actor_user_id);
        $this->assertNull($entry->actor_name);
        $this->assertSame($administrator->id, $entry->target_user_id);
        $this->assertSame('Ada Instructor', $entry->target_name);
        $this->assertSame(['role' => 'administrator'], $entry->details);

        $raw = json_encode(DB::table('audit_logs')->sole());
        foreach (['ada@example.test', self::PASSWORD, $administrator->password] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    public function test_commands_that_create_nothing_write_no_audit_entry(): void
    {
        $this->artisan('sqliguard:create-admin', ['--no-interaction' => true])->assertFailed();

        $this->artisan('sqliguard:create-admin')
            ->expectsQuestion('Name', 'Weak Password')
            ->expectsQuestion('Email address', 'weak@example.test')
            ->expectsQuestion('Password (input is hidden)', 'qwertyzz')
            ->expectsQuestion('Confirm password', 'qwertyzz')
            ->assertFailed();

        User::factory()->administrator()->create(['email' => 'taken@example.test']);
        $this->artisan('sqliguard:create-admin')
            ->expectsConfirmation(self::CONFIRM_ANOTHER, 'no')
            ->assertSuccessful();
        $this->artisan('sqliguard:create-admin')
            ->expectsConfirmation(self::CONFIRM_ANOTHER, 'yes')
            ->expectsQuestion('Name', 'Duplicate')
            ->expectsQuestion('Email address', 'taken@example.test')
            ->expectsQuestion('Password (input is hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertFailed();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_an_email_taken_between_validation_and_saving_leaves_no_account_and_no_entry(): void
    {
        // Simulates another operator saving the same email after this
        // command's uniqueness check passed (a race on the unique index).
        User::creating(function (User $user): void {
            if ($user->email === 'race@example.test' && DB::table('users')->where('email', 'race@example.test')->doesntExist()) {
                DB::table('users')->insert([
                    'name' => 'Other Operator',
                    'email' => 'race@example.test',
                    'password' => 'not-a-real-hash',
                    'role' => 'administrator',
                ]);
            }
        });

        $this->createAdministrator('race@example.test')
            ->expectsOutput('An account with this email address already exists. No account was created.')
            ->assertFailed();

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseMissing('users', ['name' => 'Ada Instructor']);
    }

    public function test_when_the_audit_entry_cannot_be_written_no_account_is_created(): void
    {
        Schema::drop('audit_logs');

        $this->assertThrows(fn () => $this->createAdministrator()->run(), QueryException::class);

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);
    }
}
