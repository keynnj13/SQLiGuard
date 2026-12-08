<?php

namespace App\Providers;

use App\Demonstrations\VulnerableModeAvailability;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Resolved once per request; see VulnerableModeAvailability.
        $this->app->scoped(VulnerableModeAvailability::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        // Who may open and run the SQL injection demonstrations: Administrators
        // and Students only; Super Admins manage the platform and run none.
        // Guests are refused because the callback requires a user. Checked by
        // DemonstrationController and RunDemonstrationRequest in addition to the
        // route middleware, and used to show or hide every demonstration link.
        Gate::define('run-demonstrations', fn (User $user): bool => $user->hasRole(Role::Administrator, Role::Student));

        // Password policy for every account password (web forms and the
        // create-admin command). The 72-character cap avoids bcrypt silently
        // ignoring anything past 72 bytes. No breach-list (uncompromised) check:
        // it calls an external API and the lab may run offline.
        Password::defaults(fn (): Password => Password::min(12)
            ->max(72)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->symbols());

        // Every demonstration run opens a fresh lab database connection.
        // Limit runs per user so one account cannot exhaust connections.
        RateLimiter::for('demonstrations', fn (Request $request): Limit => Limit::perMinute(30)
            ->by((string) $request->user()?->getAuthIdentifier()));

        // Administrator lab-control changes (Vulnerable Mode setting).
        RateLimiter::for('lab-controls', fn (Request $request): Limit => Limit::perMinute(10)
            ->by((string) $request->user()?->getAuthIdentifier()));

        // Administrator lab data resets: three attempts per minute per administrator.
        RateLimiter::for('lab-data-reset', fn (Request $request): Limit => Limit::perMinute(3)
            ->by((string) $request->user()?->getAuthIdentifier()));
    }
}
