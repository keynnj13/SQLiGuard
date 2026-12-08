<x-layouts.app title="All Comparison History">
    <x-page-header title="All Comparison History">
        @can('viewAny', App\Models\ComparisonRecord::class)
            <x-slot:actions>
                <a href="{{ route('history.index') }}" class="btn btn-outline-secondary btn-sm">My Comparison History</a>
            </x-slot:actions>
        @endcan
    </x-page-header>

    @include('history.partials.privacy')
    @include('history.partials.filters', ['action' => route('admin.history.index'), 'filters' => $filters, 'showUserFilter' => true])
    @include('history.partials.table', ['records' => $records, 'filters' => $filters, 'showUser' => true])
</x-layouts.app>
