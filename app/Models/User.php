<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Application account, stored in `public.users` on the `pgsql` connection.
 *
 * `role` and `is_active` are intentionally not mass assignable: only the
 * administrator account-management actions and the create-admin command set them.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Defaults mirrored from the migration so unsaved models observe them.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'student',
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
        ];
    }

    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isAdministrator(): bool
    {
        return $this->hasRole(Role::Administrator);
    }

    public function isSuperAdministrator(): bool
    {
        return $this->hasRole(Role::SuperAdministrator);
    }

    /**
     * The roles this account may assign to accounts through the web
     * interface: the single allowlist used by the account forms, their
     * validation and the account controller.
     *
     * Super Admins create and re-role Administrator and Student accounts;
     * Administrators create only Student accounts. Super Admin is never
     * assignable here, by anyone: it is granted only by a server-side command.
     *
     * @return list<Role>
     */
    public function assignableRoles(): array
    {
        return match ($this->role) {
            Role::SuperAdministrator => [Role::Administrator, Role::Student],
            Role::Administrator => [Role::Student],
            Role::Student => [],
        };
    }

    /**
     * The demonstration comparisons this account has run.
     *
     * @return HasMany<ComparisonRecord, $this>
     */
    public function comparisonRecords(): HasMany
    {
        return $this->hasMany(ComparisonRecord::class);
    }

    /**
     * Limit the query to administrators whose accounts are active.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function activeAdministrators(Builder $query): void
    {
        $query->where('role', Role::Administrator)->where('is_active', true);
    }

    /**
     * Limit the query to Super Admins whose accounts are active.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function activeSuperAdministrators(Builder $query): void
    {
        $query->where('role', Role::SuperAdministrator)->where('is_active', true);
    }

    /**
     * Limit the query to the accounts $viewer may see in the account list:
     * every account for a Super Admin, Student accounts and their own for an
     * Administrator, and only their own for anyone else.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $viewer): void
    {
        match ($viewer->role) {
            Role::SuperAdministrator => null,
            Role::Administrator => $query->where(fn (Builder $query) => $query
                ->where('role', Role::Student)
                ->orWhereKey($viewer->getKey())),
            Role::Student => $query->whereKey($viewer->getKey()),
        };
    }

    /**
     * Account counts per role and status, from one grouped query. Only counts
     * are read: no account (name, email or anything else) is loaded. Every
     * role is listed, in Role order, even when it has no accounts.
     *
     * @return array{
     *     roles: list<array{role: Role, active: int, inactive: int, total: int}>,
     *     active: int,
     *     inactive: int,
     *     total: int,
     * }
     */
    public static function countsByRoleAndStatus(): array
    {
        $byRole = [];

        foreach (Role::cases() as $role) {
            $byRole[$role->value] = ['role' => $role, 'active' => 0, 'inactive' => 0, 'total' => 0];
        }

        $groups = static::query()->toBase()
            ->select('role', 'is_active')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('role', 'is_active')
            ->get();

        foreach ($groups as $group) {
            $status = (bool) $group->is_active ? 'active' : 'inactive';
            $byRole[$group->role][$status] += (int) $group->aggregate;
            $byRole[$group->role]['total'] += (int) $group->aggregate;
        }

        $roles = array_values($byRole);

        return [
            'roles' => $roles,
            'active' => array_sum(array_column($roles, 'active')),
            'inactive' => array_sum(array_column($roles, 'inactive')),
            'total' => array_sum(array_column($roles, 'total')),
        ];
    }
}
