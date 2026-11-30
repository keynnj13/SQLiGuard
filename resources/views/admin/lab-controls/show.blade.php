<x-layouts.app title="Lab Controls">
    <x-page-header title="Lab Controls" description="Administrator controls for the SQL injection lab." />

    @error('vulnerable_mode')
        <div class="alert alert-danger" role="alert">{{ $message }}</div>
    @enderror

    <section class="card sg-mode sg-mode--vulnerable" aria-labelledby="vulnerable-mode-heading">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h2 id="vulnerable-mode-heading" class="h5 mb-0">Vulnerable Mode</h2>
            <span class="badge {{ $availability->isAvailable() ? 'text-bg-warning' : 'text-bg-secondary' }}" data-availability="{{ $availability->value }}">
                {{ $availability->isAvailable() ? 'Available' : 'Unavailable' }}
            </span>
        </div>
        <div class="card-body">
            <p>
                Vulnerable Mode is intentionally unsafe: it builds SQL by concatenating the submitted input into the query text
                and runs it, through the restricted read-only lab account, against fictitious demonstration data. It is only
                ever available when SQLiGuard runs in the local environment. Disabling it here refuses every Vulnerable Mode
                run; Secure Mode is not affected and keeps running.
            </p>

            @unless ($isLocal)
                <div class="alert alert-info" role="status">
                    SQLiGuard is not running in the local environment, so Vulnerable Mode is unavailable here. This setting cannot
                    make it available outside the local environment, whatever its value.
                </div>
            @endunless

            <dl class="row mb-4">
                <dt class="col-sm-4">Configured setting</dt>
                <dd class="col-sm-8" data-configured-setting>
                    @if (! $settingReadable || $setting === null)
                        <span class="badge text-bg-danger">Unknown</span>
                        <span class="d-block small text-body-secondary">The setting could not be read, so Vulnerable Mode is refused (fails closed).</span>
                    @elseif ($setting->vulnerable_mode_enabled)
                        <span class="badge text-bg-warning">Enabled</span>
                    @else
                        <span class="badge text-bg-secondary">Disabled</span>
                    @endif
                </dd>

                <dt class="col-sm-4">Environment restriction</dt>
                <dd class="col-sm-8">
                    @if ($isLocal)
                        Local environment: Vulnerable Mode may run when the setting is enabled.
                    @else
                        Not the local environment: Vulnerable Mode can never run here.
                    @endif
                </dd>

                <dt class="col-sm-4">Effective availability</dt>
                <dd class="col-sm-8">{{ $availability->label() }}</dd>

                <dt class="col-sm-4">Last changed</dt>
                <dd class="col-sm-8 mb-0">
                    @if ($setting === null)
                        Not available
                    @elseif ($setting->updatedBy)
                        {{ $setting->updated_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s') }} ({{ config('app.timezone') }})
                        by {{ $setting->updatedBy->name }} &lt;{{ $setting->updatedBy->email }}&gt;
                    @else
                        Initial setting, not changed by an administrator
                    @endif
                </dd>
            </dl>

            <div class="d-flex flex-wrap gap-2">
                @if (! $settingReadable || $setting === null || ! $setting->vulnerable_mode_enabled)
                    <form method="POST" action="{{ route('admin.lab-controls.vulnerable-mode.update') }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="vulnerable_mode_enabled" value="1">
                        <button type="submit" class="btn btn-outline-danger">Enable Vulnerable Mode</button>
                    </form>
                @endif
                @if (! $settingReadable || $setting === null || $setting->vulnerable_mode_enabled)
                    <form method="POST" action="{{ route('admin.lab-controls.vulnerable-mode.update') }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="vulnerable_mode_enabled" value="0">
                        <button type="submit" class="btn btn-primary">Disable Vulnerable Mode</button>
                    </form>
                @endif
            </div>
            <p class="small text-body-secondary mt-2 mb-0">
                The change applies to the next demonstration run. A run already in progress finishes with the setting it started with.
            </p>
        </div>
    </section>

    @can('resetLabData', App\Models\LabControlSetting::class)
        @php
            $confirmationPhrase = App\Http\Requests\Admin\ResetLabDataRequest::CONFIRMATION_PHRASE;
            $confirmationDescribedBy = $errors->has('confirmation') ? 'lab-data-reset-help lab-data-reset-error' : 'lab-data-reset-help';
        @endphp
        <section class="card sg-card-danger mt-4" aria-labelledby="lab-data-reset-heading">
            <div class="card-header">
                <h2 id="lab-data-reset-heading" class="h5 mb-0">Reset lab demonstration data</h2>
            </div>
            <div class="card-body">
                <p>
                    Restores the fictitious demonstration data to its original sample records. It replaces the current records
                    in these five lab tables, including any lab data that was added or changed by hand since the last reset:
                </p>

                <div class="table-responsive">
                    <table class="table table-sm w-auto mb-3">
                        <caption class="visually-hidden">Lab tables replaced by a reset</caption>
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Lab table</th>
                                <th scope="col" class="text-end">Sample records restored</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (App\Demonstrations\LabDemoDataResetter::expectedRowCounts() as $labTable => $sampleRows)
                                <tr>
                                    <td><code>{{ $labTable }}</code></td>
                                    <td class="text-end">{{ $sampleRows }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <ul class="mb-3">
                    <li>It does not affect application accounts, comparison history, the Vulnerable Mode setting or database permissions.</li>
                    <li>The fake lab passwords are regenerated, except the published sample password for <code>demo.analyst</code>.</li>
                    <li>Everything is replaced in one step: if the reset fails, nothing is changed.</li>
                </ul>

                @error('lab_data_reset')
                    <div class="alert alert-danger" role="alert">{{ $message }}</div>
                @enderror

                <form method="POST" action="{{ route('admin.lab-controls.lab-data.reset') }}" novalidate>
                    @csrf
                    <div class="mb-3">
                        <label for="lab-data-reset-confirmation" class="form-label">
                            Type <strong>{{ $confirmationPhrase }}</strong> to confirm
                        </label>
                        <input type="text" id="lab-data-reset-confirmation" name="confirmation"
                               class="form-control @error('confirmation') is-invalid @enderror"
                               aria-describedby="{{ $confirmationDescribedBy }}"
                               autocomplete="off" spellcheck="false" required>
                        <div id="lab-data-reset-help" class="form-text">The current lab records cannot be recovered after a reset.</div>
                        @error('confirmation')
                            <div id="lab-data-reset-error" class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <button type="submit" class="btn btn-danger">Reset lab data</button>
                </form>
            </div>
        </section>
    @endcan
</x-layouts.app>
