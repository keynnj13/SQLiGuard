<x-layouts.app title="My Comparison History">
    <x-page-header title="My Comparison History">
        @can('run-demonstrations')
            <x-slot:actions>
                <a href="{{ route('demonstrations.index') }}" class="btn btn-outline-primary btn-sm">Run a demonstration</a>
            </x-slot:actions>
        @endcan
    </x-page-header>

    @include('history.partials.privacy')
    @include('history.partials.filters', ['action' => route('history.index'), 'filters' => $filters, 'showUserFilter' => false])
    @include('history.partials.table', ['records' => $records, 'filters' => $filters, 'showUser' => false])
</x-layouts.app>
