{{-- Mode status badge ($status: executed, failed or refused). The text, not the colour, carries the meaning. --}}
@php
    [$statusLabel, $statusTone] = match ($status) {
        App\Demonstrations\ModeResult::EXECUTED => ['Executed', 'success'],
        App\Demonstrations\ModeResult::FAILED => ['Failed', 'danger'],
        default => ['Not run (refused)', 'neutral'],
    };
@endphp
<x-status-badge :tone="$statusTone">{{ $statusLabel }}</x-status-badge>
