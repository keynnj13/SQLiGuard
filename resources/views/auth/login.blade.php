<x-layouts.app title="Log in">
    @php
        $emailDescribedBy = $errors->has('email') ? 'email-error' : null;
        $passwordDescribedBy = $errors->has('password') ? 'password-error' : null;
    @endphp
    <div class="sg-auth">
        <section class="sg-auth__brand" aria-label="About SQLiGuard">
            <x-brand-logo framed class="sg-auth__logo" />
            <p class="sg-auth__name">SQLiGuard</p>
            <p class="sg-auth__tagline">Know how SQL injection works. Understand how to prevent it.</p>
            <p class="sg-auth__description">
                Explore the difference between vulnerable SQL queries and secure parameterized queries through controlled,
                hands-on demonstrations.
            </p>
            <ul class="sg-auth__features">
                <li><x-icon name="code" /> Compare vulnerable and parameterized queries.</li>
                <li><x-icon name="flask" /> Explore SQL injection in a controlled laboratory.</li>
                <li><x-icon name="shield" /> Understand how secure query construction protects data.</li>
            </ul>
        </section>

        <section class="sg-auth__form" aria-labelledby="login-heading">
            <p class="sg-eyebrow mb-2">Sign in</p>
            <h1 id="login-heading" class="mb-2">Welcome back</h1>
            <p class="text-body-secondary mb-4">Log in with the email address and password of your SQLiGuard account.</p>

            <form method="POST" action="{{ route('login.store') }}" novalidate>
                @csrf

                <div class="mb-3">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email" id="email" name="email" value="{{ old('email') }}"
                           class="form-control @error('email') is-invalid @enderror"
                           @if ($emailDescribedBy) aria-describedby="{{ $emailDescribedBy }}" aria-invalid="true" @endif
                           required autofocus autocomplete="username">
                    @error('email')
                        <div id="email-error" class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-4">
                    <label for="password" class="form-label">Password</label>
                    <div class="sg-password-field">
                        <input type="password" id="password" name="password"
                               class="form-control @error('password') is-invalid @enderror"
                               @if ($passwordDescribedBy) aria-describedby="{{ $passwordDescribedBy }}" aria-invalid="true" @endif
                               required autocomplete="current-password">
                        {{-- Shown only when JavaScript runs (resources/js/app.js); the field works without it. --}}
                        <button type="button" class="sg-password-toggle" data-password-toggle="password"
                                aria-controls="password" aria-pressed="false" hidden>Show<span class="visually-hidden"> password</span></button>
                        @error('password')
                            <div id="password-error" class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg w-100">Log in</button>
            </form>

            <div class="sg-auth__note">
                <x-icon name="info" />
                <span>Accounts are created by your administrator. There is no self-registration.</span>
            </div>
        </section>
    </div>
</x-layouts.app>
