<x-layouts.app title="Edit account">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <x-page-header title="Edit account">
                <x-slot:actions>
                    @if ($user->is_active)
                        <x-status-badge tone="success">Active</x-status-badge>
                    @else
                        <x-status-badge tone="danger">Inactive</x-status-badge>
                    @endif
                </x-slot:actions>
            </x-page-header>

            <div class="card sg-card-accent">
                <div class="card-body p-4">
                    <form method="POST" action="{{ route('admin.users.update', $user) }}" novalidate>
                        @csrf
                        @method('PUT')

                        @include('admin.users.partials.form', ['user' => $user, 'roles' => $roles, 'isOwnAccount' => $isOwnAccount])

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save changes</button>
                            <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>

            <p class="form-text mt-3">Activate or deactivate this account from the account list.</p>
        </div>
    </div>
</x-layouts.app>
