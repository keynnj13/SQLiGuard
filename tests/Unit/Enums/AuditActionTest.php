<?php

namespace Tests\Unit\Enums;

use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\AuditDetailType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditActionTest extends TestCase
{
    /**
     * Every action: its target rule, sources and the only details it may store.
     *
     * @return array<string, array{AuditAction, bool, list<AuditActorSource>, array<string, AuditDetailType>}>
     */
    public static function actions(): array
    {
        return [
            'super admin created' => [AuditAction::SuperAdminCreated, true, [AuditActorSource::Console], ['initial' => AuditDetailType::Boolean]],
            'account created' => [AuditAction::AccountCreated, true, [AuditActorSource::Web, AuditActorSource::Console], ['role' => AuditDetailType::Role]],
            'account updated' => [AuditAction::AccountUpdated, true, [AuditActorSource::Web], ['fields_changed' => AuditDetailType::AccountFields]],
            'password changed' => [AuditAction::AccountPasswordChanged, true, [AuditActorSource::Web], []],
            'role changed' => [AuditAction::AccountRoleChanged, true, [AuditActorSource::Web], ['from_role' => AuditDetailType::Role, 'to_role' => AuditDetailType::Role]],
            'account activated' => [AuditAction::AccountActivated, true, [AuditActorSource::Web], ['target_role' => AuditDetailType::Role]],
            'account deactivated' => [AuditAction::AccountDeactivated, true, [AuditActorSource::Web], ['target_role' => AuditDetailType::Role]],
            'vulnerable mode changed' => [AuditAction::LabVulnerableModeChanged, false, [AuditActorSource::Web], ['from' => AuditDetailType::Boolean, 'to' => AuditDetailType::Boolean]],
            'lab data reset' => [AuditAction::LabDataReset, false, [AuditActorSource::Web], []],
        ];
    }

    /**
     * @param  list<AuditActorSource>  $sources
     * @param  array<string, AuditDetailType>  $details
     */
    #[DataProvider('actions')]
    public function test_each_action_declares_its_target_sources_and_details_allowlist(AuditAction $action, bool $targetsAccount, array $sources, array $details): void
    {
        $this->assertSame($targetsAccount, $action->targetsAccount());
        $this->assertSame($sources, $action->allowedSources());
        $this->assertSame($details, $action->allowedDetails());
        $this->assertNotSame('', $action->label());
    }

    public function test_the_action_list_is_exactly_the_approved_one(): void
    {
        $this->assertSame([
            'super_admin.created',
            'account.created',
            'account.updated',
            'account.password_changed',
            'account.role_changed',
            'account.activated',
            'account.deactivated',
            'lab.vulnerable_mode_changed',
            'lab.data_reset',
        ], array_column(AuditAction::cases(), 'value'));
    }

    public function test_no_action_allows_a_details_key_that_could_hold_sensitive_data(): void
    {
        $keys = array_merge(...array_map(fn (AuditAction $action): array => array_keys($action->allowedDetails()), AuditAction::cases()));

        foreach (['email', 'password', 'password_hash', 'hash', 'ip', 'ip_address', 'user_agent', 'sql', 'bindings', 'confirmation', 'input', 'name'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys);
        }
    }

    /**
     * @return array<string, array{AuditDetailType, mixed, bool}>
     */
    public static function detailValues(): array
    {
        return [
            'boolean true' => [AuditDetailType::Boolean, true, true],
            'boolean false' => [AuditDetailType::Boolean, false, true],
            'boolean as text' => [AuditDetailType::Boolean, 'true', false],
            'boolean as number' => [AuditDetailType::Boolean, 1, false],
            'boolean null' => [AuditDetailType::Boolean, null, false],
            'role administrator' => [AuditDetailType::Role, 'administrator', true],
            'role student' => [AuditDetailType::Role, 'student', true],
            'role super admin' => [AuditDetailType::Role, 'super_administrator', true],
            'role unknown' => [AuditDetailType::Role, 'superuser', false],
            'role wrong case' => [AuditDetailType::Role, 'Administrator', false],
            'role free text' => [AuditDetailType::Role, 'grace@example.test', false],
            'role array' => [AuditDetailType::Role, ['student'], false],
            'fields name' => [AuditDetailType::AccountFields, ['name'], true],
            'fields name and email' => [AuditDetailType::AccountFields, ['name', 'email'], true],
            'fields empty' => [AuditDetailType::AccountFields, [], false],
            'fields duplicate' => [AuditDetailType::AccountFields, ['name', 'name'], false],
            'fields password' => [AuditDetailType::AccountFields, ['password'], false],
            'fields role' => [AuditDetailType::AccountFields, ['role'], false],
            'fields with a value' => [AuditDetailType::AccountFields, ['email' => 'grace@example.test'], false],
            'fields nested' => [AuditDetailType::AccountFields, [['name']], false],
            'fields as text' => [AuditDetailType::AccountFields, 'name', false],
        ];
    }

    #[DataProvider('detailValues')]
    public function test_detail_types_accept_only_their_allowed_values(AuditDetailType $type, mixed $value, bool $accepted): void
    {
        $this->assertSame($accepted, $type->accepts($value));
    }
}
