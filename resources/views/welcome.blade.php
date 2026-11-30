<x-layouts.app title="Home">
    @php
        $demonstrationIntros = [
            'tautology' => ['icon' => 'lock', 'focus' => 'Tautology-Based Login'],
            'union' => ['icon' => 'search', 'focus' => 'UNION-Based Product Search'],
            'comment' => ['icon' => 'file', 'focus' => 'Comment-Based Document Retrieval'],
        ];
    @endphp

    <section class="sg-hero" aria-labelledby="hero-heading">
        <div class="row g-4 align-items-center">
            <div class="col-lg-7">
                <p class="sg-eyebrow">Web input security demonstrator</p>
                <h1 id="hero-heading" class="sg-hero__title">
                    See how SQL injection works, and how <span>parameterized queries</span> stop it.
                </h1>
                <p class="sg-lead mb-4">
                    {{ config('app.name') }} compares vulnerable and parameterized queries against SQL injection in a controlled
                    lab environment. Every demonstration runs the same input through both, side by side, against fictitious data.
                </p>
                <div class="d-flex flex-wrap gap-2">
                    @auth
                        <a href="{{ route('dashboard') }}" class="btn btn-primary btn-lg">Go to your dashboard</a>
                    @else
                        <a href="{{ route('login') }}" class="btn btn-primary btn-lg">Log in</a>
                    @endauth
                    <a href="#how-it-works" class="btn btn-outline-primary btn-lg">How it works</a>
                </div>
            </div>
            <div class="col-lg-5 text-center">
                <x-brand-logo framed class="sg-hero__logo" />
            </div>
        </div>
    </section>

    <section id="how-it-works" class="mb-5" aria-labelledby="modes-heading">
        <p class="sg-eyebrow">Side by side</p>
        <h2 id="modes-heading" class="h3 mb-2">One input, two very different queries</h2>
        <p class="text-body-secondary mb-4">A simplified example of what each mode does with the same category search.</p>

        <div class="sg-compare">
            <article class="sg-compare__card sg-compare__card--vulnerable" aria-labelledby="home-vulnerable-heading">
                <div class="sg-compare__head">
                    <h3 id="home-vulnerable-heading" class="h6 mb-0">Vulnerable Mode</h3>
                    <span class="sg-mode-tag sg-mode-tag--vulnerable"><x-icon name="alert" class="sg-icon" /> Intentionally unsafe</span>
                </div>
                <div class="sg-compare__body">
                    <p class="small mb-2">
                        Builds the SQL query by concatenating user input into the query text, so crafted input can change the
                        structure of the query.
                    </p>
                    <pre class="sg-code mb-0"><code>SELECT name, price FROM demo_products
WHERE category = '<span class="mark px-0">stationery' OR '1'='1</span>'</code></pre>
                </div>
            </article>

            <article class="sg-compare__card sg-compare__card--secure" aria-labelledby="home-secure-heading">
                <div class="sg-compare__head">
                    <h3 id="home-secure-heading" class="h6 mb-0">Secure Mode</h3>
                    <span class="sg-mode-tag sg-mode-tag--secure"><x-icon name="shield" class="sg-icon" /> Parameterized</span>
                </div>
                <div class="sg-compare__body">
                    <p class="small mb-2">
                        Sends the same input as a bound parameter, separate from the query text, so the input is always treated
                        as data and can never change the intended query structure.
                    </p>
                    <pre class="sg-code mb-0"><code>SELECT name, price FROM demo_products
WHERE category = ?

-- bound value: "stationery' OR '1'='1"</code></pre>
                </div>
            </article>
        </div>
        <p class="text-body-secondary small mt-3 mb-0">
            Both modes run the same input side by side so their queries, results, and explanations can be compared directly.
        </p>
    </section>

    <section class="mb-5" aria-labelledby="demonstrations-heading">
        <p class="sg-eyebrow">Demonstrations</p>
        <h2 id="demonstrations-heading" class="h3 mb-4">Three classic injection techniques</h2>
        <div class="row g-4">
            @foreach (App\Enums\DemonstrationType::cases() as $type)
                @php
                    $intro = $demonstrationIntros[$type->value];
                @endphp
                <div class="col-md-4">
                    <article class="card h-100 sg-card-accent">
                        <div class="card-body">
                            <span class="sg-feature-icon"><x-icon :name="$intro['icon']" /></span>
                            <p class="small text-body-secondary fw-semibold mb-1">{{ $intro['focus'] }}</p>
                            <h3 class="h5">{{ $type->demonstration()->title() }}</h3>
                            <p class="card-text text-body-secondary mb-0">{{ $type->demonstration()->scenario() }}</p>
                        </div>
                    </article>
                </div>
            @endforeach
        </div>
    </section>

    <section class="card mb-2" aria-labelledby="lab-heading">
        <div class="card-body p-4">
            <div class="row g-4 align-items-center">
                <div class="col-md-8">
                    <p class="sg-eyebrow">Controlled laboratory</p>
                    <h2 id="lab-heading" class="h4">Built for supervised, local lab use</h2>
                    <ul class="text-body-secondary mb-0">
                        <li>Vulnerable Mode runs only in the local environment, through a restricted read-only lab account, and an administrator can switch it off.</li>
                        <li>Demonstrations only read fictitious lab tables; application accounts and history live in a separate schema the lab account cannot reach.</li>
                        <li>Accounts are created by an administrator. There is no self-registration.</li>
                    </ul>
                </div>
                <div class="col-md-4">
                    <div class="d-flex align-items-center gap-3">
                        <span class="sg-feature-icon sg-feature-icon--navy mb-0"><x-icon name="database" /></span>
                        <p class="small text-body-secondary mb-0">All demonstration data is fictitious and can be restored to its original sample records by an administrator.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>
</x-layouts.app>
