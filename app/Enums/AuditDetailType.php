<?php

namespace App\Enums;

/**
 * The only kinds of value an audit entry's `details` may hold. Each allowed
 * details key has exactly one type (AuditAction::allowedDetails()), so no
 * free text, form value or identifier can be stored in an audit entry.
 */
enum AuditDetailType: string
{
    /**
     * true or false.
     */
    case Boolean = 'boolean';

    /**
     * One App\Enums\Role value.
     */
    case Role = 'role';

    /**
     * A non-empty list, without duplicates, of ACCOUNT_FIELDS names.
     */
    case AccountFields = 'account_fields';

    /**
     * Account fields whose change may be recorded (by name, never by value).
     *
     * @var list<string>
     */
    public const array ACCOUNT_FIELDS = ['name', 'email'];

    /**
     * Whether the value is allowed for this type.
     */
    public function accepts(mixed $value): bool
    {
        return match ($this) {
            self::Boolean => is_bool($value),
            self::Role => is_string($value) && Role::tryFrom($value) !== null,
            self::AccountFields => is_array($value)
                && $value !== []
                && array_is_list($value)
                && array_filter($value, is_string(...)) === $value
                && count($value) === count(array_unique($value))
                && array_diff($value, self::ACCOUNT_FIELDS) === [],
        };
    }
}
