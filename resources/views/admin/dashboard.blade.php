<x-layouts.app title="Administrator dashboard">
    <x-page-header title="Administrator dashboard" :description="'Welcome, '.auth()->user()->name.'.'">
        <x-slot:actions>
            <x-brand-mark size="lg" />
        </x-slot:actions>
    </x-page-header>

    <h2 class="sg-section-title">Teaching lab</h2>
    <div class="row g-4">
        <div class="col-md-6">
            <div class="card h-100 sg-card-hover">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon"><x-icon name="flask" /></span>
                    <h3 class="h5 card-title">Demonstrations</h3>
                    <p class="card-text text-body-secondary">Run the tautology, UNION and comment-based injection comparisons used in class.</p>
                    <a href="{{ route('demonstrations.index') }}" class="btn btn-primary mt-auto align-self-start">Open demonstrations</a>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card h-100 sg-card-hover">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon sg-feature-icon--warning"><x-icon name="sliders" /></span>
                    <h3 class="h5 card-title">Lab Controls</h3>
                    <p class="card-text text-body-secondary">Enable or disable Vulnerable Mode, and reset the fictitious lab data. Vulnerable Mode can never run outside the local environment, and Secure Mode is never affected.</p>
                    <a href="{{ route('admin.lab-controls.show') }}" class="btn btn-primary mt-auto align-self-start">Open Lab Controls</a>
                </div>
            </div>
        </div>
    </div>

    <h2 class="sg-section-title">Administration</h2>
    <div class="row g-4">
        <div class="col-md-6 col-lg-4">
            <div class="card h-100 sg-card-hover">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon sg-feature-icon--navy"><x-icon name="users" /></span>
                    <h3 class="h5 card-title">Accounts</h3>
                    <p class="card-text text-body-secondary">Create Administrator and Student/Tester accounts, edit them, and activate or deactivate access.</p>
                    <a href="{{ route('admin.users.index') }}" class="btn btn-outline-primary mt-auto align-self-start">Manage accounts</a>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4">
            <div class="card h-100 sg-card-hover">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon sg-feature-icon--navy"><x-icon name="history" /></span>
                    <h3 class="h5 card-title">All Comparison History</h3>
                    <p class="card-text text-body-secondary">Review every user's recorded comparisons. Inputs, SQL and returned records are never stored.</p>
                    <a href="{{ route('admin.history.index') }}" class="btn btn-outline-primary mt-auto align-self-start">View all history</a>
                </div>
            </div>
        </div>
        <div class="col-md-12 col-lg-4">
            <div class="card h-100 sg-card-hover">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon sg-feature-icon--navy"><x-icon name="history" /></span>
                    <h3 class="h5 card-title">My Comparison History</h3>
                    <p class="card-text text-body-secondary">The comparisons you ran yourself.</p>
                    <a href="{{ route('history.index') }}" class="btn btn-outline-primary mt-auto align-self-start">View my history</a>
                </div>
            </div>
        </div>
    </div>

    @include('dashboards.partials.analytics', [
        'dashboardRoute' => 'admin.dashboard',
        'historyRoute' => 'admin.history.index',
        'scopeDescription' => 'System-wide figures for every user\'s comparisons, including inactive accounts. Only aggregate counts are shown.',
    ])
</x-layouts.app>
