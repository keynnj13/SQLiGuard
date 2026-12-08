<x-layouts.app title="Student dashboard">
    <x-page-header title="Student/Tester dashboard" :description="'Welcome, '.auth()->user()->name.'.'">
        <x-slot:actions>
            <x-brand-mark size="lg" />
        </x-slot:actions>
    </x-page-header>

    @include('dashboards.partials.analytics', [
        'dashboardRoute' => 'student.dashboard',
        'historyRoute' => 'history.index',
        'scopeDescription' => 'Figures for your own comparisons only.',
    ])

    <h2 class="sg-section-title">Your workspace</h2>
    <div class="row g-4">
        <div class="col-md-7">
            <div class="card h-100 sg-card-hover sg-card-accent">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon"><x-icon name="flask" /></span>
                    <h3 class="h5 card-title">SQL injection demonstrations</h3>
                    <p class="card-text text-body-secondary">
                        Compare Vulnerable Mode and Secure Mode side by side for tautology, UNION and comment-based injection.
                    </p>
                    <a href="{{ route('demonstrations.index') }}" class="btn btn-primary mt-auto align-self-start">Open demonstrations</a>
                </div>
            </div>
        </div>
        <div class="col-md-5">
            <div class="card h-100 sg-card-hover">
                <div class="card-body d-flex flex-column">
                    <span class="sg-feature-icon sg-feature-icon--navy"><x-icon name="history" /></span>
                    <h3 class="h5 card-title">My Comparison History</h3>
                    <p class="card-text text-body-secondary">
                        Review the comparisons you ran. Your inputs, the generated SQL and returned records are never stored.
                    </p>
                    <a href="{{ route('history.index') }}" class="btn btn-outline-primary mt-auto align-self-start">View my history</a>
                </div>
            </div>
        </div>
    </div>
</x-layouts.app>
