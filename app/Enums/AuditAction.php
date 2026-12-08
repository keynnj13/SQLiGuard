<?php

namespace App\Enums;

/**
 * The fixed list of audited administrative actions. The string values are
 * stored in `audit_logs.action`; keep them in sync with the literal list in
 * the create_audit_logs_table migration.
 *
 * Each action declares where it may come from, whether it concerns a user
 * account, and the only details keys (with their value types) it may store.
 */
enum AuditAction: string
{
    case SuperAdminCreated = 'super_admin.created';
    case AccountCreated = 'account.created';
    case AccountUpdated = 'account.updated';
    case AccountPasswordChanged = 'account.password_changed';
    case AccountRoleChanged = 'account.role_changed';
    case AccountActivated = 'account.activated';
    case AccountDeactivated = 'account.deactivated';
    case LabVulnerableModeChanged = 'lab.vulnerable_mode_changed';
    case LabDataReset = 'lab.data_reset';

    /**
     * Human-readable name shown in the interface.
     */
    public function label(): string
    {
        return match ($this) {
            self::SuperAdminCreated => 'Super Admin account created',
            self::AccountCreated => 'Account created',
            self::AccountUpdated => 'Account details updated',
            self::AccountPasswordChanged => 'Account password changed',
            self::AccountRoleChanged => 'Account role changed',
            self::AccountActivated => 'Account activated',
            self::AccountDeactivated => 'Account deactivated',
            self::LabVulnerableModeChanged => 'Vulnerable Mode setting changed',
            self::LabDataReset => 'Lab demonstration data reset',
        };
    }

    /**
     * Whether the action concerns a user account (the target). Lab actions
     * have no target account.
     */
    public function targetsAccount(): bool
    {
        return ! str_starts_with($this->value, 'lab.');
    }

    /**
     * Where the action may be recorded from. Super Admins are created only by
     * the server command; administrator accounts also by create-admin.
     *
     * @return list<AuditActorSource>
     */
    public function allowedSources(): array
    {
        return match ($this) {
            self::SuperAdminCreated => [AuditActorSource::Console],
            self::AccountCreated => [AuditActorSource::Web, AuditActorSource::Console],
            default => [AuditActorSource::Web],
        };
    }

    /**
     * The only details keys this action may store, with their value types.
     *
     * @return array<string, AuditDetailType>
     */
    public function allowedDetails(): array
    {
        return match ($this) {
            self::SuperAdminCreated => ['initial' => AuditDetailType::Boolean],
            self::AccountCreated => ['role' => AuditDetailType::Role],
            self::AccountUpdated => ['fields_changed' => AuditDetailType::AccountFields],
            self::AccountPasswordChanged, self::LabDataReset => [],
            self::AccountRoleChanged => ['from_role' => AuditDetailType::Role, 'to_role' => AuditDetailType::Role],
            self::AccountActivated, self::AccountDeactivated => ['target_role' => AuditDetailType::Role],
            self::LabVulnerableModeChanged => ['from' => AuditDetailType::Boolean, 'to' => AuditDetailType::Boolean],
        };
    }
}
