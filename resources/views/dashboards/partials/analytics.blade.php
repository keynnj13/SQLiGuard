{{--
    Comparison analytics (P5-C), shared by the student, administrator and
    Super Admin dashboards. $summary is ComparisonStatistics::summarize() output, or null
    when the statistics could not be loaded. Only fixed labels and aggregate
    counts are shown; every value is escaped. Each chart's canvas is
    decorative (aria-hidden) and has an adjacent data table with the same figures.

    Expects: $summary, $period, $dashboardRoute, $historyRoute, $scopeDescription.
--}}
@php
    $periods = \App\Demonstrations\ComparisonStatistics::PERIODS;
    $outcomeLabels = \App\Demonstrations\ComparisonStatistics::OUTCOMES;
    $statusLabels = ['executed' => 'Executed', 'failed' => 'Failed', 'refused' => 'Refused'];
@endphp
<section class="sg-analytics" aria-labelledby="analytics-heading">
    <h2 class="sg-section-title" id="analytics-heading">Comparison analytics</h2>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
        <p class="text-body-secondary mb-0">{{ $scopeDescription }}</p>
        <nav aria-label="Analytics period">
            <ul class="nav nav-pills sg-period-nav">
                @foreach ($periods as $value => $label)
                    <li class="nav-item">
                        @if ((string) $value === $period)
                            <a class="nav-link active" href="{{ route($dashboardRoute, ['period' => $value]) }}" aria-current="page">{{ $label }}</a>
                        @else
                            <a class="nav-link" href="{{ route($dashboardRoute, ['period' => $value]) }}">{{ $label }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </nav>
    </div>

    @if ($summary === null)
        <div class="alert alert-warning" role="status">
            Summaries are temporarily unavailable. Your comparison history is not affected; please try again later.
        </div>
    @elseif (! $summary['anyRecords'])
        <div class="card sg-empty-state">
            <div class="card-body">
                <p class="mb-2 fw-semibold">No comparisons have been recorded yet.</p>
                @php($canRunDemonstrations = auth()->user()?->can('run-demonstrations') ?? false)
                <p class="text-body-secondary {{ $canRunDemonstrations ? 'mb-3' : 'mb-0' }}">Figures appear here after a demonstration comparison is run.</p>
                @if ($canRunDemonstrations)
                    <a href="{{ route('demonstrations.index') }}" class="btn btn-outline-primary btn-sm">Open demonstrations</a>
                @endif
            </div>
        </div>
    @elseif ($summary['total'] === 0)
        <div class="card sg-empty-state">
            <div class="card-body">
                <p class="mb-2 fw-semibold">No comparisons in the selected period.</p>
                <p class="text-body-secondary mb-3">{{ $summary['periodLabel'] }} has no recorded comparisons.</p>
                <a href="{{ route($dashboardRoute, ['period' => \App\Demonstrations\ComparisonStatistics::PERIOD_ALL]) }}" class="btn btn-outline-primary btn-sm">Show all time</a>
            </div>
        </div>
    @else
        <h3 class="visually-hidden">Summary for {{ $summary['periodLabel'] }}</h3>
        <div class="row g-3 sg-stats">
            <div class="col-sm-6 col-lg">
                <div class="sg-stat h-100">
                    <p class="sg-stat__label">Comparisons</p>
                    <p class="sg-stat__value">{{ number_format($summary['total']) }}</p>
                    <p class="sg-stat__note">{{ $summary['periodLabel'] }}</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg">
                <div class="sg-stat h-100">
                    <p class="sg-stat__label">Different results among compared runs</p>
                    @if ($summary['differentRate'] === null)
                        <p class="sg-stat__value">—</p>
                        <p class="sg-stat__note">No compared runs in this period</p>
                    @else
                        <p class="sg-stat__value">{{ $summary['differentRate'] }}%</p>
                        <p class="sg-stat__note">{{ number_format($summary['outcomes']['different']) }} of {{ number_format($summary['compared']) }} compared runs</p>
                    @endif
                </div>
            </div>
            <div class="col-sm-6 col-lg">
                <div class="sg-stat h-100">
                    <p class="sg-stat__label">Not compared</p>
                    <p class="sg-stat__value">{{ number_format($summary['outcomes']['not_compared']) }}</p>
                    <p class="sg-stat__note">A mode did not execute, so no comparison was made</p>
                </div>
            </div>
            @if ($summary['users'] !== null)
                <div class="col-sm-6 col-lg">
                    <div class="sg-stat h-100">
                        <p class="sg-stat__label">Users with comparisons</p>
                        <p class="sg-stat__value">{{ number_format($summary['users']) }}</p>
                        <p class="sg-stat__note">Including inactive accounts</p>
                    </div>
                </div>
            @endif
            <div class="col-sm-6 col-lg">
                <div class="sg-stat h-100">
                    <p class="sg-stat__label">Last comparison</p>
                    <p class="sg-stat__value sg-stat__value--small">
                        <time datetime="{{ $summary['lastComparisonAt']->toIso8601String() }}">{{ $summary['lastComparisonAt']->format('Y-m-d H:i') }}</time>
                    </p>
                    <p class="sg-stat__note">{{ config('app.timezone') }}</p>
                </div>
            </div>
        </div>

        <div class="row g-4 mt-1">
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h3 class="h6 card-title" id="chart-demonstrations-heading">Outcomes by demonstration</h3>
                        <div class="sg-chart" aria-hidden="true">
                            <canvas id="sg-chart-demonstrations"></canvas>
                        </div>
                        <div class="table-responsive mt-3">
                            <table class="table table-sm mb-0">
                                <caption>Outcomes by demonstration, {{ strtolower($summary['periodLabel']) }} (data for the chart above)</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Demonstration</th>
                                        @foreach ($outcomeLabels as $label)
                                            <th scope="col" class="text-end">{{ $label }}</th>
                                        @endforeach
                                        <th scope="col" class="text-end">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($summary['byDemonstration'] as $row)
                                        <tr>
                                            <th scope="row">{{ $row['label'] }}</th>
                                            @foreach (array_keys($outcomeLabels) as $key)
                                                <td class="text-end">{{ number_format($row[$key]) }}</td>
                                            @endforeach
                                            <td class="text-end">{{ number_format($row['total']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h3 class="h6 card-title" id="chart-activity-heading">Activity per day</h3>
                        <p class="small text-body-secondary mb-2">
                            @if ($period === \App\Demonstrations\ComparisonStatistics::PERIOD_ALL)
                                The most recent {{ count($summary['activity']) }} calendar days ({{ config('app.timezone') }}).
                            @else
                                {{ count($summary['activity']) }} calendar days ({{ config('app.timezone') }}), including today.
                            @endif
                        </p>
                        <div class="sg-chart" aria-hidden="true">
                            <canvas id="sg-chart-activity"></canvas>
                        </div>
                        <details class="mt-3">
                            <summary>Show the activity data table</summary>
                            <div class="table-responsive sg-activity-table mt-2">
                                <table class="table table-sm mb-0">
                                    <caption>Comparisons per day (data for the chart above)</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">Date</th>
                                            <th scope="col" class="text-end">Comparisons</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($summary['activity'] as $day)
                                            <tr>
                                                <th scope="row"><time datetime="{{ $day['date'] }}">{{ $day['date'] }}</time></th>
                                                <td class="text-end">{{ number_format($day['count']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4 mt-1">
            <div class="col-lg-7">
                <div class="card h-100">
                    <div class="card-body">
                        <h3 class="h6 card-title" id="classification-outcome-heading">Classification label and observed outcome</h3>
                        <p class="small text-body-secondary" id="classification-outcome-note">
                            This table compares the payload classifier's labels with observed result differences only.
                            The label describes the form of the input, and the outcome describes whether the two modes returned
                            different results. It does not measure detection accuracy or show whether an attack worked.
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0" aria-labelledby="classification-outcome-heading" aria-describedby="classification-outcome-note">
                                <thead>
                                    <tr>
                                        <th scope="col">Classifier label</th>
                                        @foreach ($outcomeLabels as $label)
                                            <th scope="col" class="text-end">{{ $label }}</th>
                                        @endforeach
                                        <th scope="col" class="text-end">Total</th>
                                    </tr>
                                </thead>
                                @foreach (['attackLike' => 'Attack-like label (UNION, tautology or comment)', 'other' => 'Normal or unknown label'] as $group => $groupLabel)
                                    <tbody>
                                        @foreach ($summary['categories'] as $row)
                                            @if ($row['attackLike'] === ($group === 'attackLike'))
                                                <tr>
                                                    <th scope="row" class="fw-normal">{{ $row['label'] }}</th>
                                                    @foreach (array_keys($outcomeLabels) as $key)
                                                        <td class="text-end">{{ number_format($row[$key]) }}</td>
                                                    @endforeach
                                                    <td class="text-end">{{ number_format($row['total']) }}</td>
                                                </tr>
                                            @endif
                                        @endforeach
                                        <tr class="sg-subtotal">
                                            <th scope="row">{{ $groupLabel }}</th>
                                            @foreach (array_keys($outcomeLabels) as $key)
                                                <td class="text-end">{{ number_format($summary['classificationVsOutcome'][$group][$key]) }}</td>
                                            @endforeach
                                            <td class="text-end">{{ number_format($summary['classificationVsOutcome'][$group]['total']) }}</td>
                                        </tr>
                                    </tbody>
                                @endforeach
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card h-100">
                    <div class="card-body">
                        <h3 class="h6 card-title" id="mode-status-heading">Mode statuses</h3>
                        <div class="table-responsive">
                            <table class="table table-sm" aria-labelledby="mode-status-heading">
                                <thead>
                                    <tr>
                                        <th scope="col">Status</th>
                                        <th scope="col" class="text-end">Vulnerable Mode</th>
                                        <th scope="col" class="text-end">Secure Mode</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($statusLabels as $status => $label)
                                        <tr>
                                            <th scope="row" class="fw-normal">{{ $label }}</th>
                                            <td class="text-end">{{ number_format($summary['vulnerable'][$status]) }}</td>
                                            <td class="text-end">{{ array_key_exists($status, $summary['secure']) ? number_format($summary['secure'][$status]) : 'Not applicable' }}</td>
                                        </tr>
                                    @endforeach
                                    <tr>
                                        <th scope="row" class="fw-normal">Results truncated at the row limit</th>
                                        <td class="text-end">{{ number_format($summary['truncated']) }}</td>
                                        <td class="text-end">Not applicable</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <h3 class="h6 mt-3" id="failure-heading">Failures by error category</h3>
                        @if ($summary['vulnerable']['failed'] + $summary['secure']['failed'] === 0)
                            <p class="small text-body-secondary mb-0">No failed attempts in this period.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm mb-0" aria-labelledby="failure-heading">
                                    <thead>
                                        <tr>
                                            <th scope="col">Error category</th>
                                            <th scope="col" class="text-end">Vulnerable Mode</th>
                                            <th scope="col" class="text-end">Secure Mode</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($summary['errors'] as $error)
                                            @if ($error['vulnerable'] + $error['secure'] > 0)
                                                <tr>
                                                    <th scope="row" class="fw-normal">{{ $error['label'] }}</th>
                                                    <td class="text-end">{{ number_format($error['vulnerable']) }}</td>
                                                    <td class="text-end">{{ number_format($error['secure']) }}</td>
                                                </tr>
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <p class="mt-3 mb-0">
            <a href="{{ route($historyRoute, $summary['from'] === null ? [] : ['from' => $summary['from']]) }}">View these comparisons in the history</a>
        </p>

        <script type="application/json" id="sg-dashboard-chart-data">@json(\App\Demonstrations\ComparisonStatistics::chartData($summary))</script>
        @vite('resources/js/dashboard.js')
    @endif
</section>
