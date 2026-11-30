{{--
    Shown whenever Vulnerable Mode is effectively available: the same check as
    the server-side enforcement (App\Demonstrations\VulnerableMode), which
    requires the `local` environment and the administrator setting (Lab
    Controls) to be enabled. When an administrator disables it, the banner is
    not shown and the demonstration pages explain why.

    role="note" (not "alert"): the banner is on every page, and an alert role
    would make screen readers interrupt with it on each page load.
--}}
@if (App\Demonstrations\VulnerableMode::isAvailable())
    <div class="alert alert-warning sg-lab-warning border-0 rounded-0 mb-0" role="note" aria-label="Lab environment warning">
        <div class="container sg-lab-warning__inner">
            <x-icon name="alert" class="sg-lab-warning__icon" />
            <div>
                <strong>Lab environment warning:</strong>
                Vulnerable Mode is available in this local environment. It intentionally executes unsafe SQL against
                fake demonstration data for teaching purposes only. Never deploy this application to a public or production server.
            </div>
        </div>
    </div>
@endif
