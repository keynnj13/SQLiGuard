{{-- Comparison outcome badge from results_differ (bool|null). The text, not the colour, carries the meaning. --}}
@php
    [$outcomeLabel, $outcomeTone] = match ($resultsDiffer) {
        true => ['Different results', 'danger'],
        false => ['Same results', 'success'],
        default => ['Not compared', 'neutral'],
    };
@endphp
<x-status-badge :tone="$outcomeTone" data-outcome="{{ $resultsDiffer === null ? 'not_compared' : ($resultsDiffer ? 'different' : 'same') }}">{{ $outcomeLabel }}</x-status-badge>
