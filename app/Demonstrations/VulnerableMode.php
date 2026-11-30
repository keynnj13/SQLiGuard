<?php

namespace App\Demonstrations;

use App\Enums\VulnerableModeState;

/**
 * Single source of truth for whether Vulnerable Mode may run.
 *
 * Vulnerable execution is only ever allowed when the application runs in the
 * `local` environment AND an administrator has not disabled it (Lab
 * Controls). The administrator setting can only make this stricter: it is
 * never read outside `local`. A missing or unreadable setting refuses.
 *
 * Enforced on the server (DemonstrationRunner and VulnerableQueryExecutor);
 * the lab warning banner and the demonstration pages use the same check. The
 * state is resolved once per request (VulnerableModeAvailability), so every
 * check in a request sees the same answer.
 */
final class VulnerableMode
{
    public static function isAvailable(): bool
    {
        return self::state()->isAvailable();
    }

    /**
     * The availability state for the current request, including why it is refused.
     */
    public static function state(): VulnerableModeState
    {
        return app(VulnerableModeAvailability::class)->state();
    }
}
