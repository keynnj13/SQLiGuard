<x-layouts.app title="Audit Log">
    <x-page-header title="Audit Log" description="A read-only record of administrative actions: Super Admin provisioning, account changes and Lab Controls changes, newest first." />

    <div class="alert alert-info" role="note">
        <p class="mb-1">
            Names are shown as they were when each action was recorded, so a later rename does not change an entry.
            "Server command" marks actions taken by an operator on the server rather than through the web interface.
        </p>
        <p class="mb-0">
            Entries never contain passwords, email addresses, form values or request details, and they cannot be changed or deleted here.
        </p>
    </div>

    @include('platform.partials.audit-table', [
        'entries' => $entries,
        'caption' => 'Audit entries, newest first',
        'emptyMessage' => 'No administrative actions have been recorded yet.',
    ])

    <div class="mt-3">
        {{ $entries->links() }}
    </div>
</x-layouts.app>
