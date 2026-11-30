<x-layouts.error code="429" title="Too many requests">
    <p class="mb-0">You sent too many requests in a short time. Wait a minute, then try again.</p>

    <x-slot:actions>
        <a href="{{ route('home') }}" class="btn btn-primary">Go to the home page</a>
    </x-slot:actions>
</x-layouts.error>
