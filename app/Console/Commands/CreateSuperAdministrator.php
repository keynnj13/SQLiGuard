<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use PDOException;

/**
 * Creates a Super Admin account interactively. This server command is the only
 * way to create a Super Admin: the web interface never assigns that role.
 *
 * The same command creates the initial Super Admin and any additional (backup)
 * Super Admin. When a Super Admin account already exists, whatever its status,
 * it says so and asks for confirmation, defaulting to No.
 *
 * The password is read with hidden input, validated against the application
 * password policy (Password::defaults()), stored only as a hash (User `hashed`
 * cast), and never written to the console or logs. Database errors are shown
 * as fixed messages and are not reported, because their SQL bindings would
 * contain the password hash.
 *
 * The account and its audit entry (super_admin.created, source `console`,
 * details `initial`) are committed in one transaction. On PostgreSQL the
 * transaction first takes a transaction-scoped advisory lock, so concurrent
 * runs are serialized, and then checks again whether a Super Admin exists:
 * if that changed since the confirmation was asked, nothing is created. A row
 * lock cannot do this, because the initial case has no row to lock.
 */
#[Signature('sqliguard:create-super-admin')]
#[Description('Create a Super Admin account (prompts for name, email and a hidden password)')]
class CreateSuperAdministrator extends Command
{
    /**
     * The application-chosen key of the PostgreSQL advisory lock held while a
     * Super Admin account is created. It is released at commit or rollback.
     */
    public const int PROVISIONING_LOCK_KEY = 7_314_853_160_041_001;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('This command prompts for a password and must be run interactively.');

            return self::FAILURE;
        }

        $initial = ! $this->superAdministratorExists();

        if ($initial) {
            $this->info('No Super Admin account exists yet. This creates the initial Super Admin account.');
        } else {
            $this->warn('A Super Admin account already exists.');

            if (! $this->confirm('Create an additional Super Admin account?', false)) {
                $this->info('No account was created.');

                return self::SUCCESS;
            }
        }

        $input = [
            'name' => trim((string) $this->ask('Name')),
            'email' => Str::lower(trim((string) $this->ask('Email address'))),
            'password' => (string) $this->secret('Password (input is hidden)'),
            'password_confirmation' => (string) $this->secret('Confirm password'),
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            $this->line('No account was created.');

            return self::FAILURE;
        }

        $user = new User;
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
            'role' => Role::SuperAdministrator,
            'is_active' => true,
        ]);

        try {
            $created = DB::transaction(function () use ($user, $initial): bool {
                $this->lockProvisioning();

                if ($this->superAdministratorExists() === $initial) {
                    return false;
                }

                $user->save();
                AuditLog::record(AuditAction::SuperAdminCreated, null, $user, ['initial' => $initial]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('An account with this email address already exists. No account was created.');

            return self::FAILURE;
        } catch (PDOException $exception) {
            $this->error($this->databaseFailureMessage($exception));

            return self::FAILURE;
        }

        if (! $created) {
            $this->error('The Super Admin accounts changed while this command was running. No account was created. Run the command again.');

            return self::FAILURE;
        }

        $this->info("Super Admin account created for {$user->email}.");

        return self::SUCCESS;
    }

    /**
     * Whether any Super Admin account exists, active or not.
     */
    private function superAdministratorExists(): bool
    {
        return User::query()->where('role', Role::SuperAdministrator)->exists();
    }

    /**
     * Serialize Super Admin provisioning on PostgreSQL until the surrounding
     * transaction ends. Other drivers (the SQLite test database) allow only
     * one writing transaction at a time and take no advisory lock.
     */
    private function lockProvisioning(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'pgsql') {
            $connection->select('select pg_advisory_xact_lock(?)', [self::PROVISIONING_LOCK_KEY]);
        }
    }

    /**
     * A fixed message for a database failure: never the exception message,
     * which contains the SQL and its bindings.
     */
    private function databaseFailureMessage(PDOException $exception): string
    {
        $sqlState = $exception->errorInfo[0] ?? null;

        if ($sqlState === '55P03') {
            return 'Another account change is in progress. No account was created. Run the command again when it has finished.';
        }

        $code = is_string($sqlState) && preg_match('/^[0-9A-Z]{5}$/', $sqlState) === 1 ? " (SQLSTATE {$sqlState})" : '';

        return "A database error{$code} prevented the account from being saved. No account was created.";
    }
}
