<x-layouts.app title="Invalid Dashboard Period">
    <x-page-header title="Invalid dashboard period" />

    <div class="alert alert-danger" role="alert">
        <p class="mb-2">The dashboard could not be shown for this request:</p>
        <ul class="mb-0">
            @foreach ($messages as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>

    <a href="{{ $clearUrl }}" class="btn btn-outline-secondary">Back to the dashboard</a>
</x-layouts.app>
