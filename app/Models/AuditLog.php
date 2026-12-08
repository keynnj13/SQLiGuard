<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\Role;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * One administrative audit entry in `public.audit_logs` (application connection).
 *
 * Entries are written only by record(), which must run inside the database
 * transaction of the change being recorded, so a change and its entry are
 * committed or rolled back together. The application never updates or
 * deletes an entry: model events and the query builder refuse it, and there
 * is no automatic purging.
 *
 * Stored: the source (web or server command), the acting and target account
 * IDs with a snapshot of their display names at that moment, the action, and
 * details restricted to each action's allowlist (AuditAction::allowedDetails()).
 * Never stored: email addresses, passwords or hashes, form values, SQL or
 * bindings, IP addresses or browser details.
 *
 * Limitation: immutability is enforced by the application only. The table
 * owner (sqliguard_app) or anyone with direct database access can still
 * change rows.
 *
 * @property-read int $id
 * @property-read CarbonImmutable $occurred_at
 * @property-read AuditActorSource $actor_source
 * @property-read int|null $actor_user_id
 * @property-read string|null $actor_name
 * @property-read AuditAction $action
 * @property-read int|null $target_user_id
 * @property-read string|null $target_name
 * @property-read array<string, bool|string|list<string>> $details
 */
class AuditLog extends Model
{
    public const CREATED_AT = 'occurred_at';

    /**
     * Entries are never updated.
     */
    public const UPDATED_AT = null;

    public const string TRANSACTION_REQUIRED_MESSAGE = 'Audit entries must be written inside the database transaction of the change they record.';

    public const string RECORD_ONLY_MESSAGE = 'Audit entries can only be written through AuditLog::record().';

    public const string IMMUTABLE_MESSAGE = 'Audit entries are immutable: the application never updates or deletes them.';

    /**
     * Display labels for the account fields an `account.updated` entry may name
     * (AuditDetailType::ACCOUNT_FIELDS).
     *
     * @var array<string, string>
     */
    private const array ACCOUNT_FIELD_LABELS = ['name' => 'Name', 'email' => 'Email address'];

    /**
     * The column is timestamptz and the PostgreSQL session time zone can
     * differ from the application's, so timestamps carry their offset.
     *
     * @var string
     */
    protected $dateFormat = 'Y-m-d H:i:sP';

    /**
     * True only while record() saves its entry.
     */
    private static bool $recording = false;

    /**
     * Record an audited action inside the current database transaction.
     *
     * A null actor means a server command (source `console`). Details must
     * use only the keys and value types the action allows; enum values are
     * stored as their string value.
     *
     * @param  array<string, bool|string|BackedEnum|list<string>>  $details
     *
     * @throws LogicException when called outside a transaction or with
     *                        anything the action does not allow (nothing is written)
     */
    public static function record(AuditAction $action, ?User $actor, ?User $target, array $details = []): self
    {
        $entry = new self;

        if ($entry->getConnection()->transactionLevel() === 0) {
            throw new LogicException(self::TRANSACTION_REQUIRED_MESSAGE);
        }

        $source = $actor === null ? AuditActorSource::Console : AuditActorSource::Web;

        if (! in_array($source, $action->allowedSources(), true)) {
            throw new LogicException("The [{$action->value}] action cannot be recorded from the [{$source->value}] source.");
        }

        if ($action->targetsAccount() !== ($target !== null)) {
            throw new LogicException($action->targetsAccount()
                ? "The [{$action->value}] action requires a target account."
                : "The [{$action->value}] action has no target account.");
        }

        $entry->forceFill([
            'actor_source' => $source,
            'actor_user_id' => $actor?->getKey(),
            'actor_name' => self::displayNameOf($actor),
            'action' => $action,
            'target_user_id' => $target?->getKey(),
            'target_name' => self::displayNameOf($target),
            'details' => (object) self::allowlistedDetails($action, $details),
        ]);

        self::$recording = true;

        try {
            $entry->save();
        } finally {
            self::$recording = false;
        }

        return $entry;
    }

    /**
     * Whether record() is saving an entry right now.
     */
    public static function isRecording(): bool
    {
        return self::$recording;
    }

    /**
     * Newest entries first. The ID breaks ties between entries recorded at
     * the same moment, so the order (and each page) is always the same; the
     * (occurred_at, id) index serves it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function newestFirst(Builder $query): void
    {
        $query->orderByDesc('occurred_at')->orderByDesc('id');
    }

    /**
     * The entry's details for display: one fixed label and value per detail.
     *
     * Only the details keys the action allows, holding a value of their
     * allowed type, are described; anything else in the stored row is
     * ignored. Values are shown only as fixed words, role labels or
     * account field labels, never as stored text or JSON.
     *
     * @return list<array{label: string, value: string}>
     */
    public function displayedDetails(): array
    {
        $details = is_array($this->details) ? $this->details : [];
        $displayed = [];

        foreach ($this->action->allowedDetails() as $key => $type) {
            if (! array_key_exists($key, $details) || ! $type->accepts($details[$key])) {
                continue;
            }

            $value = $details[$key];

            $displayed[] = match ($key) {
                'initial' => ['label' => 'First Super Admin account', 'value' => $value ? 'Yes' : 'No'],
                'role' => ['label' => 'Role', 'value' => Role::from($value)->label()],
                'target_role' => ['label' => 'Account role', 'value' => Role::from($value)->label()],
                'from_role' => ['label' => 'Previous role', 'value' => Role::from($value)->label()],
                'to_role' => ['label' => 'New role', 'value' => Role::from($value)->label()],
                'fields_changed' => ['label' => 'Fields changed', 'value' => implode(', ', array_map(
                    fn (string $field): string => self::ACCOUNT_FIELD_LABELS[$field],
                    $value,
                ))],
                'from' => ['label' => 'Previous setting', 'value' => $value ? 'Enabled' : 'Disabled'],
                'to' => ['label' => 'New setting', 'value' => $value ? 'Enabled' : 'Disabled'],
            };
        }

        return $displayed;
    }

    /**
     * The account that performed the action (null for a server command).
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * The account the action concerned (null for lab actions).
     *
     * @return BelongsTo<User, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'actor_source' => AuditActorSource::class,
            'action' => AuditAction::class,
            'details' => 'array',
        ];
    }

    /**
     * Refuse every write that does not come from record(), and every update or delete.
     */
    protected static function booted(): void
    {
        static::creating(function (): void {
            if (! self::$recording) {
                throw new LogicException(self::RECORD_ONLY_MESSAGE);
            }
        });

        static::updating(fn (): never => throw new LogicException(self::IMMUTABLE_MESSAGE));
        static::deleting(fn (): never => throw new LogicException(self::IMMUTABLE_MESSAGE));
    }

    /**
     * Mass inserts, updates and deletes skip model events, so the query
     * builder for this model refuses them too. Only the insert made by
     * record() is allowed. Reads are unaffected.
     */
    protected function newBaseQueryBuilder(): QueryBuilder
    {
        $connection = $this->getConnection();

        return new class($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()) extends QueryBuilder
        {
            public function insertGetId(array $values, $sequence = null)
            {
                if (! AuditLog::isRecording()) {
                    throw new LogicException(AuditLog::RECORD_ONLY_MESSAGE);
                }

                return parent::insertGetId($values, $sequence);
            }

            public function insert(array $values): never
            {
                throw new LogicException(AuditLog::RECORD_ONLY_MESSAGE);
            }

            public function insertOrIgnore(array $values): never
            {
                throw new LogicException(AuditLog::RECORD_ONLY_MESSAGE);
            }

            public function insertOrIgnoreReturning(array $values, array $returning = ['*'], array|string|null $uniqueBy = null): never
            {
                throw new LogicException(AuditLog::RECORD_ONLY_MESSAGE);
            }

            public function insertUsing(array $columns, $query): never
            {
                throw new LogicException(AuditLog::RECORD_ONLY_MESSAGE);
            }

            public function insertOrIgnoreUsing(array $columns, $query): never
            {
                throw new LogicException(AuditLog::RECORD_ONLY_MESSAGE);
            }

            public function upsert(array $values, array|string $uniqueBy, ?array $update = null): never
            {
                throw new LogicException(AuditLog::IMMUTABLE_MESSAGE);
            }

            public function update(array $values): never
            {
                throw new LogicException(AuditLog::IMMUTABLE_MESSAGE);
            }

            public function updateFrom(array $values): never
            {
                throw new LogicException(AuditLog::IMMUTABLE_MESSAGE);
            }

            public function delete($id = null): never
            {
                throw new LogicException(AuditLog::IMMUTABLE_MESSAGE);
            }

            public function truncate(): never
            {
                throw new LogicException(AuditLog::IMMUTABLE_MESSAGE);
            }
        };
    }

    /**
     * The display name to snapshot for a saved account (null for none).
     *
     * @throws LogicException when the account is unsaved or has no name
     */
    private static function displayNameOf(?User $account): ?string
    {
        if ($account === null) {
            return null;
        }

        $name = $account->getAttribute('name');

        if (! $account->exists || $account->getKey() === null || ! is_string($name) || $name === '') {
            throw new LogicException('Audit entries can only name saved accounts that have a display name.');
        }

        return $name;
    }

    /**
     * Validate the details against the action's allowlist.
     *
     * Exception messages name the offending key, never its value.
     *
     * @param  array<array-key, mixed>  $details
     * @return array<string, bool|string|list<string>>
     *
     * @throws LogicException
     */
    private static function allowlistedDetails(AuditAction $action, array $details): array
    {
        $allowed = $action->allowedDetails();
        $validated = [];

        foreach ($details as $key => $value) {
            $type = $allowed[$key] ?? throw new LogicException("The [{$key}] details key is not allowed for the [{$action->value}] action.");
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (! $type->accepts($value)) {
                throw new LogicException("The [{$key}] details value is not an allowed {$type->value} value for the [{$action->value}] action.");
            }

            $validated[(string) $key] = $value;
        }

        ksort($validated);

        return $validated;
    }
}
