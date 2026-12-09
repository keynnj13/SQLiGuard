{{--
    One comparison panel. Expects: $result (App\Demonstrations\ModeResult), $columns (list<string>).
    Every value is escaped with {{ }}; input segments are wrapped in <span class="mark">.
--}}
@php
    $isVulnerable = $result->isVulnerable();
    [$statusTone, $statusLabel] = match ($result->status) {
        App\Demonstrations\ModeResult::EXECUTED => ['success', 'Executed'],
        App\Demonstrations\ModeResult::FAILED => ['danger', 'Database error'],
        App\Demonstrations\ModeResult::REFUSED => ['neutral', 'Skipped (restricted)'],
        default => ['neutral', 'Not executed'],
    };
@endphp
<section class="card h-100 sg-mode {{ $isVulnerable ? 'sg-mode--vulnerable' : 'sg-mode--secure' }}" aria-labelledby="{{ $result->mode }}-heading">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h2 id="{{ $result->mode }}-heading" class="h5 mb-1">{{ $isVulnerable ? 'Vulnerable Mode' : 'Secure Mode' }}</h2>
            @if ($isVulnerable)
                <span class="sg-mode-tag sg-mode-tag--vulnerable"><x-icon name="alert" /> Intentionally unsafe</span>
            @else
                <span class="sg-mode-tag sg-mode-tag--secure"><x-icon name="shield" /> Parameterized</span>
            @endif
            <span class="d-block small text-body-secondary mt-1">{{ $isVulnerable ? 'Input concatenated into the SQL text' : 'Parameterized query with bound values' }}</span>
        </div>
        <x-status-badge :tone="$statusTone">{{ $statusLabel }}</x-status-badge>
    </div>
    <div class="card-body">
        <h3 class="h6">{{ $isVulnerable ? 'Generated SQL' : 'SQL statement' }}</h3>
        @if ($isVulnerable)
            <pre class="sg-code"><code>@foreach ($result->segments as $segment)<span @class(['mark px-0' => $segment['input']])>{{ $segment['text'] }}</span>@endforeach</code></pre>
            <p class="small text-body-secondary mb-2">The <span class="mark px-1">highlighted</span> text is your input, inserted directly into the SQL code.</p>
            @if ($result->executedSql)
                <details class="small mb-2">
                    <summary>Executed statement (safety wrapper)</summary>
                    <pre class="sg-code mt-2"><code>{{ $result->executedSql }}</code></pre>
                    <p class="text-body-secondary mb-0">
                        SQLiGuard runs the generated SQL inside this fixed wrapper on a fresh, read-only, single-statement
                        connection. It enforces the expected columns, returns at most {{ App\Demonstrations\VulnerableQueryExecutor::ROW_LIMIT }} rows
                        and shortens long values. It does not prevent the injection itself.
                    </p>
                </details>
            @endif
        @else
            <pre class="sg-code"><code>{{ $result->sql }}</code></pre>
            <p class="small text-body-secondary mb-2">Each <code>?</code> is a placeholder. The query structure is fixed before any value is supplied.</p>
        @endif

        <h3 class="h6 mt-3">Bound parameters</h3>
        @if ($isVulnerable)
            <p class="small mb-0">None. The input is part of the SQL text itself.</p>
        @elseif ($result->bindings === [])
            <p class="small mb-0">None.</p>
        @else
            <table class="table table-sm small mb-0">
                <thead><tr><th scope="col" class="w-25">Placeholder</th><th scope="col">Value (sent separately as data)</th></tr></thead>
                <tbody>
                    @foreach ($result->bindings as $index => $binding)
                        <tr>
                            <td>#{{ $index + 1 }}</td>
                            <td><code class="text-break">{{ is_bool($binding) ? ($binding ? 'true' : 'false') : $binding }}</code></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <h3 class="h6 mt-3">Result</h3>
        @if ($result->executed())
            <p class="small fw-semibold mb-2">{{ $result->summary }}</p>
            @if ($result->rows === [])
                <p class="small text-body-secondary mb-0">No rows returned.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm table-striped small mb-0">
                        <thead>
                            <tr>
                                @foreach ($columns as $column)
                                    <th scope="col">{{ $column }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result->rows as $row)
                                <tr>
                                    @foreach ($columns as $column)
                                        <td class="text-break">{{ $row[$column] ?? 'NULL' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($result->truncated)
                    <p class="small text-body-secondary mt-1 mb-0">Only the first {{ App\Demonstrations\VulnerableQueryExecutor::ROW_LIMIT }} rows are shown.</p>
                @endif
            @endif
        @else
            <div class="alert alert-{{ $result->status === App\Demonstrations\ModeResult::REFUSED ? 'secondary' : 'warning' }} small mb-0" role="status">
                {{ $result->message }}
            </div>
        @endif
    </div>
</section>
