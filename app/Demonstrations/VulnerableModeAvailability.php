<?php

namespace App\Demonstrations;

use App\Enums\VulnerableModeState;
use App\Models\LabControlSetting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves Vulnerable Mode availability once per request (registered as a
 * scoped service; use it through App\Demonstrations\VulnerableMode).
 *
 * Rule: `local` environment AND the administrator setting is enabled. The
 * environment is checked first, so outside `local` the setting is never
 * read and can never make Vulnerable Mode available.
 *
 * Fails closed: a missing setting row, a database error or any unexpected
 * error resolves to "unavailable", with a fixed warning that contains no
 * exception, SQL, bindings or input.
 *
 * Request consistency: the resolved state is reused by every check during
 * one request (runner, executor, controller, banner), so they can never
 * disagree, even if an administrator changes the setting meanwhile. It is
 * resolved again for a new Request object (each HTTP request, including in
 * long-lived workers and tests) and after the scoped instance is cleared
 * (queue jobs, Octane), so no value outlives its request.
 */
final class VulnerableModeAvailability
{
    private ?VulnerableModeState $state = null;

    private ?object $resolvedForRequest = null;

    public function __construct(private readonly Application $app) {}

    public function state(): VulnerableModeState
    {
        $request = $this->app->bound('request') ? $this->app->make('request') : null;

        if ($this->state === null || $this->resolvedForRequest !== $request) {
            $this->resolvedForRequest = $request;
            $this->state = $this->resolve();
        }

        return $this->state;
    }

    private function resolve(): VulnerableModeState
    {
        if (! $this->app->environment('local')) {
            return VulnerableModeState::NotLocal;
        }

        try {
            $setting = LabControlSetting::query()->find(LabControlSetting::SINGLETON_ID, ['id', 'vulnerable_mode_enabled']);

            if ($setting === null) {
                Log::warning('The Vulnerable Mode setting is missing. Vulnerable Mode is disabled.');

                return VulnerableModeState::SettingUnavailable;
            }

            return $setting->vulnerable_mode_enabled === true
                ? VulnerableModeState::Available
                : VulnerableModeState::DisabledByAdministrator;
        } catch (Throwable) {
            Log::warning('The Vulnerable Mode setting could not be read. Vulnerable Mode is disabled.');

            return VulnerableModeState::SettingUnavailable;
        }
    }
}
