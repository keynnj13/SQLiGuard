<x-layouts.app title="Super Admin dashboard">
    <x-page-header title="Super Admin dashboard" :description="'Welcome, '.auth()->user()->name.'.'">
        <x-slot:actions>
            <x-brand-mark size="lg" />
        </x-slot:actions>
    </x-page-header>

    {{-- 1. Comparison analytics: the same system-wide figures as the administrator dashboard. --}}
    @include('dashboards.partials.analytics', [
        'dashboardRoute' => 'platform.dashboard',
        'historyRoute' => 'admin.history.index',
        'scopeDescription' => 'System-wide figures for every user\'s comparisons, including inactive accounts. Only aggregate counts are shown.',
    ])

    {{-- 2. Platform overview: account counts only, never names or email addresses. --}}
    <section aria-labelledby="platform-overview-heading" data-dashboard-section="platform-overview">
        <h2 class="sg-section-title" id="platform-overview-heading">Platform overview</h2>
        <p class="text-body-secondary mb-3">Accounts per role, including inactive accounts. Only counts are shown.</p>
        <div class="row g-3 sg-stats">
            @foreach ($accountCounts['roles'] as $roleCount)
                <div class="col-sm-6 col-lg-3">
                    <div class="sg-stat h-100" data-account-count="{{ $roleCount['role']->value }}">
                        <p class="sg-stat__label">{{ $roleCount['role']->label() }} accounts</p>
                        <p class="sg-stat__value">{{ number_format($roleCount['total']) }}</p>
                        <p class="sg-stat__note">{{ number_format($roleCount['active']) }} active, {{ number_format($roleCount['inactive']) }} inactive</p>
                    </div>
                </div>
            @endforeach
            <div class="col-sm-6 col-lg-3">
                <div class="sg-stat h-100" data-account-count="all">
                    <p class="sg-stat__label">All accounts</p>
                    <p class="sg-stat__value">{{ number_format($accountCounts['total']) }}</p>
                    <p class="sg-stat__note">{{ number_format($accountCounts['active']) }} active, {{ number_format($accountCounts['inactive']) }} inactive</p>
                </div>
            </div>
        </div>
    </section>

    {{-- 3. Account management. --}}
    <section aria-labelledby="account-management-heading" data-dashboard-section="account-management">
        <h2 class="sg-section-title" id="account-management-heading">Account management</h2>
        <div class="row g-4">
            @can('viewAny', App\Models\User::class)
                <div class="col-md-6">
                    <div class="card h-100 sg-card-hover">
                        <div class="card-body d-flex flex-column">
                            <span class="sg-feature-icon sg-feature-icon--navy"><x-icon name="users" /></span>
                            <h3 class="h5 card-title">Accounts</h3>
                            <p class="card-text text-body-secondary">Create Administrator and Student/Tester accounts, edit them, change their roles, and activate or deactivate access. Super Admin accounts are created only with the server command.</p>
                            <a href="{{ route('admin.users.index') }}" class="btn btn-outline-primary mt-auto align-self-start">Manage accounts</a>
                        </div>
                    </div>
                </div>
            @endcan
            @can('viewAll', App\Models\ComparisonRecord::class)
                <div class="col-md-6">
                    <div class="card h-100 sg-card-hover">
                        <div class="card-body d-flex flex-column">
                            <span class="sg-feature-icon sg-feature-icon--navy"><x-icon name="history" /></span>
                            <h3 class="h5 card-title">All Comparison History</h3>
                            <p class="card-text text-body-secondary">Review every user's recorded comparisons. Inputs, SQL and returned records are never stored.</p>
                            <a href="{{ route('admin.history.index') }}" class="btn btn-outline-primary mt-auto align-self-start">View all history</a>
                        </div>
                    </div>
                </div>
            @endcan
        </div>
    </section>

    {{-- 4. Recent administrative activity: the shared audit table. --}}
    <section aria-labelledby="recent-activity-heading" data-dashboard-section="recent-activity">
        <h2 class="sg-section-title" id="recent-activity-heading">Recent administrative activity</h2>
        <p class="text-body-secondary mb-3">The {{ App\Http\Controllers\Platform\DashboardController::RECENT_ACTIVITY_LIMIT }} most recent audit entries. Names are shown as they were when each action was recorded.</p>
        @include('platform.partials.audit-table', [
            'entries' => $recentActivity,
            'caption' => 'The most recent audit entries, newest first',
            'emptyMessage' => 'No administrative actions have been recorded yet.',
        ])
        @can('viewAny', App\Models\AuditLog::class)
            <p class="mt-3 mb-0">
                <a href="{{ route('platform.audit-log.index') }}">View the full audit log</a>
            </p>
        @endcan
    </section>

    {{-- 5. Lab Controls: the current state only; changes are made on the Lab Controls page. --}}
    <section aria-labelledby="lab-controls-heading" data-dashboard-section="lab-controls">
        <h2 class="sg-section-title" id="lab-controls-heading">Lab Controls</h2>
        <div class="card sg-card-hover">
            <div class="card-body d-flex flex-column">
                <span class="sg-feature-icon sg-feature-icon--warning"><x-icon name="sliders" /></span>
                <h3 class="h5 card-title">Vulnerable Mode</h3>
                <p class="mb-2">
                    Current state:
                    <strong data-vulnerable-mode-state="{{ $vulnerableModeState->value }}">{{ $vulnerableModeState->label() }}</strong>
                </p>
                <p class="card-text text-body-secondary">Vulnerable Mode can never run outside the local environment, and Secure Mode is never affected. Enable or disable it, or reset the fictitious lab data, on the Lab Controls page.</p>
                @can('view', App\Models\LabControlSetting::class)
                    <a href="{{ route('admin.lab-controls.show') }}" class="btn btn-primary mt-auto align-self-start">Open Lab Controls</a>
                @endcan
            </div>
        </div>
    </section>
</x-layouts.app>
