<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Requests\RunDemonstrationRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);

        $middleware->web(append: [
            EnsureAccountIsActive::class,
        ]);

        // Behind a TLS-terminating proxy (Render), trust only X-Forwarded-Proto,
        // so URLs, redirects and asset links use https. Which proxies are
        // trusted comes from TRUSTED_PROXIES (config/trustedproxy.php); unset,
        // none are, as in the local lab. X-Forwarded-For and X-Forwarded-Host
        // stay untrusted, so a client cannot change $request->ip() (part of the
        // login throttle key) or the host in generated URLs.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_PROTO);

        // Demonstration submissions must reach both modes exactly as typed,
        // including surrounding spaces. Trimming is skipped only for
        // POST /demonstrations/{tautology|union|comment}; every other request
        // is still trimmed. (TrimStrings runs before routing, so the match is
        // by method and path.)
        $middleware->trimStrings(except: [
            fn (Request $request): bool => RunDemonstrationRequest::isSubmission($request),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
