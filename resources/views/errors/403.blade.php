<x-layouts.error code="403" title="Access denied">
    <p class="mb-0">Your account does not have permission to view this page.</p>

    <x-slot:actions>
        @auth
            <a href="{{ route('dashboard') }}" class="btn btn-primary">Go to your dashboard</a>
        @else
            <a href="{{ route('login') }}" class="btn btn-primary">Log in</a>
        @endauth
    </x-slot:actions>
</x-layouts.error>
