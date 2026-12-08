<?php

namespace App\Enums;

/**
 * Where an audited action came from: a signed-in user in the web interface,
 * or an operator running a server command (no user account acts).
 */
enum AuditActorSource: string
{
    case Web = 'web';
    case Console = 'console';

    /**
     * Human-readable name shown in the interface.
     */
    public function label(): string
    {
        return match ($this) {
            self::Web => 'Web interface',
            self::Console => 'Server command',
        };
    }
}
