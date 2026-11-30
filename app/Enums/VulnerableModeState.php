<?php

namespace App\Enums;

/**
 * Why Vulnerable Mode is or is not available for the current request.
 *
 * Only Available allows vulnerable execution. Every other state refuses it,
 * with a fixed message that reveals no internal details. The reason is shown
 * on the page only; history stores just the existing `refused` status.
 */
enum VulnerableModeState: string
{
    case Available = 'available';
    case NotLocal = 'not_local';
    case DisabledByAdministrator = 'disabled_by_administrator';
    case SettingUnavailable = 'setting_unavailable';

    public function isAvailable(): bool
    {
        return $this === self::Available;
    }

    /**
     * Message shown in the refused Vulnerable Mode panel.
     */
    public function refusalMessage(): string
    {
        return match ($this) {
            self::Available => '',
            self::NotLocal => 'Vulnerable Mode is only available when SQLiGuard runs in the local lab environment, so the server refused to execute it.',
            self::DisabledByAdministrator => 'Vulnerable Mode has been disabled by an administrator, so the server refused to execute it.',
            self::SettingUnavailable => 'The Vulnerable Mode setting could not be read, so Vulnerable Mode is disabled and the server refused to execute it.',
        };
    }

    /**
     * Notice shown on the demonstration pages while Vulnerable Mode is unavailable.
     */
    public function pageNotice(): string
    {
        return match ($this) {
            self::Available => '',
            self::NotLocal => 'Vulnerable Mode is disabled because SQLiGuard is not running in the local lab environment. Only Secure Mode will run.',
            self::DisabledByAdministrator => 'Vulnerable Mode has been disabled by an administrator. Only Secure Mode will run.',
            self::SettingUnavailable => 'Vulnerable Mode is disabled because its setting could not be read. Only Secure Mode will run.',
        };
    }

    /**
     * Short label for the administrator Lab Controls page.
     */
    public function label(): string
    {
        return match ($this) {
            self::Available => 'Available',
            self::NotLocal => 'Unavailable: not the local environment',
            self::DisabledByAdministrator => 'Unavailable: disabled by an administrator',
            self::SettingUnavailable => 'Unavailable: setting could not be read',
        };
    }
}
