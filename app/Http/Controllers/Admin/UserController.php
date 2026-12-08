<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Account management for Super Admins and Administrators. Routes are in the
 * `role:super_administrator,administrator` group; every action is also
 * authorized against UserPolicy. Super Admins manage Administrator and
 * Student accounts and the status of other Super Admins; Administrators
 * manage Student accounts. The Super Admin role is never assigned here.
 *
 * Every change runs in one database transaction that first locks, in a
 * single query ordered by id, every existing account row the transaction
 * writes or names: the acting account, the target and, when the change could
 * lower an active count, every active Administrator and Super Admin
 * (lockAccounts()). Authorization is then repeated against those locked
 * rows, and the integrity rules (no self role change, no self deactivation,
 * at least one active Administrator and one active Super Admin) are decided
 * on them. The transaction takes no other row lock afterwards, so concurrent
 * requests always lock rows in the same order and cannot deadlock.
 *
 * Every change is audited in the same transaction (account.created,
 * account.updated, account.password_changed, account.role_changed,
 * account.activated, account.deactivated): if either fails, neither is
 * saved. Requests that change nothing write no entry.
 */
class UserController extends Controller
{
    /**
     * The unique index on users.email, named by Laravel's migration.
     */
    private const string EMAIL_UNIQUE_INDEX = 'users_email_unique';

    /**
     * List the accounts the acting user may see (User::visibleTo()).
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', User::class);

        return view('admin.users.index', [
            'users' => User::query()->visibleTo($request->user())->orderBy('name')->orderBy('id')->paginate(15),
        ]);
    }

    /**
     * Show the account creation form. The role dropdown offers only the roles
     * the acting user may assign; StoreUserRequest enforces the same list.
     */
    public function create(Request $request): View
    {
        Gate::authorize('create', User::class);

        return view('admin.users.create', ['roles' => $request->user()->assignableRoles()]);
    }

    /**
     * Create an active account with the chosen role.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $actor = $request->user();
        $user = new User;
        $user->forceFill([
            ...$request->safe()->only(['name', 'email', 'password']),
            'role' => $request->enum('role', Role::class),
            'is_active' => true,
        ]);

        $this->refusingDuplicateEmail(fn () => DB::transaction(function () use ($actor, $user): void {
            $lockedActor = $this->lockAccounts($actor)['actor'];
            $this->authorizeLocked($actor, $lockedActor, 'create', User::class);

            $user->save();
            AuditLog::record(AuditAction::AccountCreated, $lockedActor, $user, ['role' => $user->role]);
        }));

        return redirect()->route('admin.users.index')
            ->with('status', "Account created for {$user->email}.");
    }

    /**
     * Show the account edit form. The role dropdown offers only the roles the
     * acting user may assign; UpdateUserRequest enforces the same list.
     */
    public function edit(Request $request, User $user): View
    {
        Gate::authorize('update', $user);

        return view('admin.users.edit', [
            'user' => $user,
            'roles' => $request->user()->assignableRoles(),
            'isOwnAccount' => $user->is($request->user()),
        ]);
    }

    /**
     * Update name, email, role and (optionally) password.
     *
     * One request can record several entries, in this order and each at most
     * once: account.updated (name or email actually changed),
     * account.password_changed (a new password was entered) and
     * account.role_changed. Unchanged values record nothing.
     */
    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $actor = $request->user();

        $this->refusingDuplicateEmail(fn () => DB::transaction(function () use ($request, $user, $actor): void {
            // Only a submitted role can change the role, and so lower an active count.
            $locked = $this->lockAccounts($actor, $user, withActiveRoleHolders: $request->has('role'));
            $this->authorizeLocked($actor, $locked['actor'], 'update', $user);

            $fromRole = $user->role;
            $role = $request->enum('role', Role::class) ?? $fromRole;

            if ($role !== $fromRole) {
                $this->ensureAnActiveAccountOfEachRoleRemains($user, $locked, 'role');

                if ($user->is($actor)) {
                    throw ValidationException::withMessages(['role' => 'You cannot change your own role.']);
                }

                Gate::forUser($locked['actor'])->authorize('changeRole', $user);
            }

            $user->fill($request->safe()->only(['name', 'email']));
            $user->role = $role;
            $fieldsChanged = array_values(array_filter(['name', 'email'], fn (string $field): bool => $user->isDirty($field)));
            $passwordChanged = $request->filled('password');

            if ($passwordChanged) {
                $user->password = $request->validated('password');
            }

            $user->save();

            // Actor and target are the same account when users edit their own
            // details: both snapshots then show its saved name.
            $recordedActor = $user->is($actor) ? $user : $locked['actor'];

            if ($fieldsChanged !== []) {
                AuditLog::record(AuditAction::AccountUpdated, $recordedActor, $user, ['fields_changed' => $fieldsChanged]);
            }

            if ($passwordChanged) {
                AuditLog::record(AuditAction::AccountPasswordChanged, $recordedActor, $user);
            }

            if ($role !== $fromRole) {
                AuditLog::record(AuditAction::AccountRoleChanged, $recordedActor, $user, ['from_role' => $fromRole, 'to_role' => $role]);
            }
        }));

        // Keep the session's stored password hash (auth.session) in sync when
        // users change their own password, so they stay logged in.
        if ($user->is($actor)) {
            $actor->refresh();
        }

        return redirect()->route('admin.users.index')
            ->with('status', "Account updated for {$user->email}.");
    }

    /**
     * Allow the account to log in again. An account that is already active is
     * left unchanged and nothing is recorded.
     */
    public function activate(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('changeStatus', $user);
        $actor = $request->user();

        DB::transaction(function () use ($actor, $user): void {
            $locked = $this->lockAccounts($actor, $user);
            $this->authorizeLocked($actor, $locked['actor'], 'changeStatus', $user);

            if ($user->is_active) {
                return;
            }

            $user->forceFill(['is_active' => true])->save();
            AuditLog::record(AuditAction::AccountActivated, $locked['actor'], $user, ['target_role' => $user->role]);
        });

        return back()->with('status', "Account activated for {$user->email}.");
    }

    /**
     * Block the account from logging in and end its open sessions on their
     * next request. An account that is already inactive is left unchanged and
     * nothing is recorded.
     */
    public function deactivate(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('changeStatus', $user);
        $actor = $request->user();

        DB::transaction(function () use ($actor, $user): void {
            $locked = $this->lockAccounts($actor, $user, withActiveRoleHolders: true);
            $this->authorizeLocked($actor, $locked['actor'], 'changeStatus', $user);
            $this->ensureAnActiveAccountOfEachRoleRemains($user, $locked, 'account');

            if ($user->is($actor)) {
                throw ValidationException::withMessages(['account' => 'You cannot deactivate your own account.']);
            }

            if (! $user->is_active) {
                return;
            }

            $user->forceFill(['is_active' => false])->save();
            AuditLog::record(AuditAction::AccountDeactivated, $locked['actor'], $user, ['target_role' => $user->role]);
        });

        return back()->with('status', "Account deactivated for {$user->email}.");
    }

    /**
     * Lock, in one query ordered by id, the acting account, the target and,
     * with $withActiveRoleHolders, every active Administrator and Super Admin,
     * and reload the target from its locked row. Must be called inside a
     * transaction, before any other row is locked or written.
     *
     * Locking the acting account too means the audit entry's foreign keys
     * never wait on another transaction, and the request is decided against
     * the actor's committed role and status. The returned id lists are
     * complete only with $withActiveRoleHolders.
     *
     * @return array{actor: User, activeAdministratorIds: list<int>, activeSuperAdministratorIds: list<int>}
     */
    private function lockAccounts(User $actor, ?User $target = null, bool $withActiveRoleHolders = false): array
    {
        $locked = User::query()
            ->where(fn (Builder $query) => $query
                ->whereKey(array_values(array_unique(array_filter([$actor->getKey(), $target?->getKey()]))))
                ->when($withActiveRoleHolders, fn (Builder $query) => $query
                    ->orWhere(fn (Builder $query) => $query->activeAdministrators())
                    ->orWhere(fn (Builder $query) => $query->activeSuperAdministrators())))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $lockedActor = $locked->find($actor->getKey());
        abort_if($lockedActor === null, Response::HTTP_FORBIDDEN);

        if ($target !== null) {
            $current = $locked->find($target->getKey());
            abort_if($current === null, Response::HTTP_NOT_FOUND);
            $target->setRawAttributes($current->getAttributes(), true);
        }

        $activeIdsOf = fn (Role $role): array => $locked
            ->filter(fn (User $account): bool => $account->role === $role && $account->is_active)
            ->values()
            ->modelKeys();

        return [
            'actor' => $lockedActor,
            'activeAdministratorIds' => $activeIdsOf(Role::Administrator),
            'activeSuperAdministratorIds' => $activeIdsOf(Role::SuperAdministrator),
        ];
    }

    /**
     * Repeat the authorization against the locked rows: the acting account
     * must still be active with the role its request was validated for, and
     * may still perform $ability on the account as it is now.
     */
    private function authorizeLocked(User $actor, User $lockedActor, string $ability, User|string $subject): void
    {
        abort_unless($lockedActor->is_active && $lockedActor->role === $actor->role, Response::HTTP_FORBIDDEN);

        Gate::forUser($lockedActor)->authorize($ability, $subject);
    }

    /**
     * Refuse a change that would leave no active Administrator or no active
     * Super Admin: the target is the only active account of its role.
     *
     * @param  array{activeAdministratorIds: list<int>, activeSuperAdministratorIds: list<int>}  $locked  from lockAccounts() with $withActiveRoleHolders
     *
     * @throws ValidationException
     */
    private function ensureAnActiveAccountOfEachRoleRemains(User $user, array $locked, string $errorKey): void
    {
        if ($locked['activeAdministratorIds'] === [$user->getKey()]) {
            throw ValidationException::withMessages([
                $errorKey => 'At least one active administrator must remain. Activate or promote another administrator first.',
            ]);
        }

        if ($locked['activeSuperAdministratorIds'] === [$user->getKey()]) {
            throw ValidationException::withMessages([
                $errorKey => 'At least one active Super Admin must remain. Activate another Super Admin first.',
            ]);
        }
    }

    /**
     * Run $change and turn a violation of the unique email index, the final
     * authority when two requests save the same email at once, into the
     * field error validation gives. Only that index is handled: any other
     * database error propagates and is reported as usual. Nothing from the
     * exception (SQL, bindings, the password hash) is shown or logged.
     *
     * @throws ValidationException
     */
    private function refusingDuplicateEmail(callable $change): void
    {
        try {
            $change();
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->violatesUniqueEmail($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }
    }

    /**
     * PostgreSQL reports SQLSTATE 23505 with the index name, which Laravel
     * extracts; SQLite (the test database) reports only the table and column.
     */
    private function violatesUniqueEmail(UniqueConstraintViolationException $exception): bool
    {
        return match (DB::connection($exception->getConnectionName())->getDriverName()) {
            'pgsql' => ($exception->errorInfo[0] ?? null) === '23505' && $exception->index === self::EMAIL_UNIQUE_INDEX,
            'sqlite' => str_contains($exception->getPrevious()?->getMessage() ?? '', 'UNIQUE constraint failed: users.email'),
            default => false,
        };
    }
}
