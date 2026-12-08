@props(['title' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ $title ? $title.' · '.config('app.name') : config('app.name') }}</title>
        <link rel="icon" type="image/png" href="{{ asset('images/branding/sqliguard-mark.png') }}">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="d-flex flex-column min-vh-100 bg-body-tertiary">
        <a class="visually-hidden-focusable sg-skip-link" href="#main-content">Skip to main content</a>

        <header>
            <nav class="navbar navbar-expand-lg sg-navbar" data-bs-theme="dark" aria-label="Main">
                <div class="container">
                    <a class="navbar-brand" href="{{ route('home') }}">
                        <x-brand-mark decorative />
                        <span class="sg-navbar__name">
                            <strong>{{ config('app.name') }}</strong>
                            <small class="d-none d-sm-block">Web Input Security Demonstrator</small>
                        </span>
                    </a>
                    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav"
                            aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
                        <span class="navbar-toggler-icon"></span>
                    </button>
                    <div class="collapse navbar-collapse" id="mainNav">
                        <ul class="navbar-nav me-auto">
                            @auth
                                @php
                                    $dashboardRoute = auth()->user()->role->homeRoute();
                                @endphp
                                <li class="nav-item">
                                    <a class="nav-link @if (request()->routeIs($dashboardRoute)) active @endif"
                                       @if (request()->routeIs($dashboardRoute)) aria-current="page" @endif
                                       href="{{ route($dashboardRoute) }}">Dashboard</a>
                                </li>
                                @can('run-demonstrations')
                                    <li class="nav-item">
                                        <a class="nav-link @if (request()->routeIs('demonstrations.*')) active @endif"
                                           @if (request()->routeIs('demonstrations.*')) aria-current="page" @endif
                                           href="{{ route('demonstrations.index') }}">Demonstrations</a>
                                    </li>
                                @endcan
                                @can('viewAny', App\Models\ComparisonRecord::class)
                                    <li class="nav-item">
                                        <a class="nav-link @if (request()->routeIs('history.*')) active @endif"
                                           @if (request()->routeIs('history.*')) aria-current="page" @endif
                                           href="{{ route('history.index') }}">History</a>
                                    </li>
                                @endcan
                                {{--
                                    Administration menu: shown only when the user may open at least one
                                    of its destinations; every link keeps its own @can check. The
                                    routes are also protected by their role: middleware and the policies.
                                --}}
                                @php
                                    $canOpenAdministration = auth()->user()->can('viewAll', App\Models\ComparisonRecord::class)
                                        || auth()->user()->can('view', App\Models\LabControlSetting::class)
                                        || auth()->user()->can('viewAny', App\Models\User::class)
                                        || auth()->user()->can('viewAny', App\Models\AuditLog::class);
                                    $inAdministration = request()->routeIs('admin.history.*', 'admin.lab-controls.*', 'admin.users.*', 'platform.audit-log.*');
                                @endphp
                                @if ($canOpenAdministration)
                                    <li class="nav-item dropdown">
                                        <button type="button" id="administrationMenu"
                                                class="nav-link dropdown-toggle @if ($inAdministration) active @endif"
                                                data-bs-toggle="dropdown" aria-expanded="false">
                                            Administration
                                            @if ($inAdministration)
                                                <span class="visually-hidden">(current section)</span>
                                            @endif
                                        </button>
                                        <ul class="dropdown-menu" aria-labelledby="administrationMenu">
                                            @can('viewAll', App\Models\ComparisonRecord::class)
                                                <li>
                                                    <a class="dropdown-item @if (request()->routeIs('admin.history.*')) active @endif"
                                                       @if (request()->routeIs('admin.history.*')) aria-current="page" @endif
                                                       href="{{ route('admin.history.index') }}">All History</a>
                                                </li>
                                            @endcan
                                            @can('view', App\Models\LabControlSetting::class)
                                                <li>
                                                    <a class="dropdown-item @if (request()->routeIs('admin.lab-controls.*')) active @endif"
                                                       @if (request()->routeIs('admin.lab-controls.*')) aria-current="page" @endif
                                                       href="{{ route('admin.lab-controls.show') }}">Lab Controls</a>
                                                </li>
                                            @endcan
                                            @can('viewAny', App\Models\User::class)
                                                <li>
                                                    <a class="dropdown-item @if (request()->routeIs('admin.users.*')) active @endif"
                                                       @if (request()->routeIs('admin.users.*')) aria-current="page" @endif
                                                       href="{{ route('admin.users.index') }}">Accounts</a>
                                                </li>
                                            @endcan
                                            @can('viewAny', App\Models\AuditLog::class)
                                                <li>
                                                    <a class="dropdown-item @if (request()->routeIs('platform.audit-log.*')) active @endif"
                                                       @if (request()->routeIs('platform.audit-log.*')) aria-current="page" @endif
                                                       href="{{ route('platform.audit-log.index') }}">Audit Log</a>
                                                </li>
                                            @endcan
                                        </ul>
                                    </li>
                                @endif
                            @else
                                <li class="nav-item">
                                    <a class="nav-link @if (request()->routeIs('home')) active @endif"
                                       @if (request()->routeIs('home')) aria-current="page" @endif
                                       href="{{ route('home') }}">Home</a>
                                </li>
                            @endauth
                        </ul>
                        <ul class="navbar-nav align-items-lg-center gap-2 gap-lg-0">
                            @auth
                                <li class="nav-item">
                                    <span class="navbar-text sg-navbar__user me-lg-3">
                                        {{ auth()->user()->name }}
                                        <span class="badge text-bg-secondary ms-1">{{ auth()->user()->role->label() }}</span>
                                    </span>
                                </li>
                                <li class="nav-item">
                                    <form method="POST" action="{{ route('logout') }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-light btn-sm">Log out</button>
                                    </form>
                                </li>
                            @else
                                <li class="nav-item">
                                    <a class="nav-link @if (request()->routeIs('login')) active @endif"
                                       @if (request()->routeIs('login')) aria-current="page" @endif
                                       href="{{ route('login') }}">Log in</a>
                                </li>
                            @endauth
                        </ul>
                    </div>
                </div>
            </nav>
        </header>

        <x-lab-warning />

        <main id="main-content" class="container flex-grow-1 py-4" tabindex="-1">
            @if (session('status'))
                <div class="alert alert-success alert-dismissible fade show" role="status">
                    {{ session('status') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            {{ $slot }}
        </main>

        <footer class="sg-footer py-3">
            <div class="container small text-body-secondary sg-footer__inner">
                <x-brand-mark decorative />
                <span class="sg-footer__text">{{ config('app.name') }} &middot; SQL injection demonstrator for a controlled lab environment. All demonstration data is fictitious.</span>
            </div>
        </footer>
    </body>
</html>
