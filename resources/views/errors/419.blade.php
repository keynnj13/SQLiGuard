<x-layouts.error code="419" title="Page expired">
    <p class="mb-0">
        The form was open for too long or your session ended, so it was not submitted.
        Go back, reload the page and try again.
    </p>

    <x-slot:actions>
        <a href="{{ route('home') }}" class="btn btn-primary">Go to the home page</a>
    </x-slot:actions>
</x-layouts.error>
