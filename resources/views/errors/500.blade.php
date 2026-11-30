{{-- No lab warning and no session or user lookups: the failure may be the database itself. --}}
<x-layouts.error code="500" title="Server error" :lab-warning="false">
    <p class="mb-0">
        Something went wrong on the server, so your request could not be completed.
        Try again later. If the problem continues, contact your administrator.
    </p>

    <x-slot:actions>
        <a href="{{ route('home') }}" class="btn btn-primary">Go to the home page</a>
    </x-slot:actions>
</x-layouts.error>
