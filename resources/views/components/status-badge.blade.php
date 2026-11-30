@props(['tone' => 'neutral'])
{{--
    A short status label. The text carries the meaning; the tone only
    reinforces it. Tones: success, danger (error), warning, info, primary,
    neutral (not run, disabled or no status).
--}}
@php
    $toneClass = match ($tone) {
        'success' => 'text-bg-success',
        'danger' => 'text-bg-danger',
        'warning' => 'text-bg-warning',
        'info' => 'text-bg-info',
        'primary' => 'text-bg-primary',
        default => 'text-bg-secondary',
    };
@endphp
<span {{ $attributes->class(['badge', $toneClass]) }}>{{ $slot }}</span>
