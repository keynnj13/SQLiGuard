<x-layouts.error code="404" title="Page not found">
    <p class="mb-0">The page you requested does not exist or is not available to your account.</p>

    <x-slot:actions>
        <a href="{{ route('home') }}" class="btn btn-primary">Go to the home page</a>
    </x-slot:actions>
</x-layouts.error>
