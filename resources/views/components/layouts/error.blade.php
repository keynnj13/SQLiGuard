@props(['code', 'title', 'labWarning' => true])
{{--
    Shared layout for HTTP error pages. It is standalone on purpose: it does not
    use the authenticated navigation, so it renders the same for guests and
    when no session was started (for example an unknown URL). It shows only
    fixed text: never the exception, its message, SQL or configuration.

    labWarning: show the lab warning banner. The 500 page turns it off,
    because the banner reads the Vulnerable Mode setting from the database,
    which may be the failure being reported.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ $title }} · {{ config('app.name') }}</title>
        <link rel="icon" type="image/png" href="{{ asset('images/branding/sqliguard-mark.png') }}">

        @vite(['resources/css/app.css'])
    </head>
    <body class="d-flex flex-column min-vh-100 bg-body-tertiary">
        <a class="visually-hidden-focusable sg-skip-link" href="#main-content">Skip to main content</a>

        <header>
            <nav class="navbar sg-navbar" data-bs-theme="dark" aria-label="Main">
                <div class="container">
                    <a class="navbar-brand" href="{{ route('home') }}">
                        <x-brand-mark decorative />
                        <span class="sg-navbar__name">
                            <strong>{{ config('app.name') }}</strong>
                            <small class="d-none d-sm-block">Web Input Security Demonstrator</small>
                        </span>
                    </a>
                </div>
            </nav>
        </header>

        @if ($labWarning)
            <x-lab-warning />
        @endif

        <main id="main-content" class="container flex-grow-1" tabindex="-1">
            <div class="sg-error">
                <x-brand-mark size="lg" />
                <p class="sg-error__code">Error {{ $code }}</p>
                <h1 class="h3 mb-3">{{ $title }}</h1>
                <div class="text-body-secondary">{{ $slot }}</div>
                @isset($actions)
                    <div class="sg-error__actions">{{ $actions }}</div>
                @endisset
            </div>
        </main>

        <footer class="sg-footer py-3">
            <div class="container small text-body-secondary sg-footer__inner">
                <x-brand-mark decorative />
                <span class="sg-footer__text">{{ config('app.name') }} &middot; SQL injection demonstrator for a controlled lab environment. All demonstration data is fictitious.</span>
            </div>
        </footer>
    </body>
</html>
