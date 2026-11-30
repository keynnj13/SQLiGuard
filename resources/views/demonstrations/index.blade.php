<x-layouts.app title="Demonstrations">
    <x-page-header title="SQL injection demonstrations"
                   description="Each demonstration runs the same input through a deliberately vulnerable query and a parameterized query, side by side, against fictitious lab data." />

    @unless ($vulnerableModeAvailable)
        <div class="alert alert-info" role="status">
            {{ $vulnerableModeNotice }}
        </div>
    @endunless

    <div class="d-flex flex-wrap gap-3 mb-4 small" aria-label="Modes compared in every demonstration">
        <span class="sg-mode-tag sg-mode-tag--vulnerable"><x-icon name="alert" /> Vulnerable Mode: input concatenated into the SQL text</span>
        <span class="sg-mode-tag sg-mode-tag--secure"><x-icon name="shield" /> Secure Mode: parameterized query with bound values</span>
    </div>

    @php
        $icons = ['tautology' => 'lock', 'union' => 'search', 'comment' => 'file'];
    @endphp
    <div class="row g-4">
        @foreach ($types as $type)
            @php
                $definition = $type->demonstration();
            @endphp
            <div class="col-md-4">
                <div class="card h-100 sg-card-hover sg-card-accent">
                    <div class="card-body d-flex flex-column">
                        <span class="sg-feature-icon"><x-icon :name="$icons[$type->value] ?? 'code'" /></span>
                        <h2 class="h5 card-title">{{ $definition->title() }}</h2>
                        <p class="card-text small text-body-secondary">{{ $definition->scenario() }}</p>
                        <p class="card-text small">{{ $definition->whatItTests() }}</p>
                        <a href="{{ route('demonstrations.show', $type) }}" class="btn btn-primary mt-auto align-self-start">Open demonstration</a>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</x-layouts.app>
