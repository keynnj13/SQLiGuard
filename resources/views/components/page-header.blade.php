@props(['title', 'description' => null])
{{--
    The page's heading area: the page's only <h1>, an optional description and
    an optional action area.

    - description: a plain string (escaped), or a named slot for richer text.
    - actions: an optional named slot for buttons, links or sub-navigation.
--}}
@php($hasDescription = $description instanceof Illuminate\View\ComponentSlot ? $description->isNotEmpty() : filled($description))
<div {{ $attributes->class(['sg-page-header']) }}>
    <div class="sg-page-header__text">
        <h1 class="h3 {{ $hasDescription ? 'mb-1' : 'mb-0' }}">{{ $title }}</h1>
        @if ($description instanceof Illuminate\View\ComponentSlot && $hasDescription)
            <div class="sg-page-header__description">{{ $description }}</div>
        @elseif ($hasDescription)
            <p class="sg-page-header__description">{{ $description }}</p>
        @endif
    </div>
    @if (isset($actions) && $actions->isNotEmpty())
        <div class="sg-page-header__actions">{{ $actions }}</div>
    @endif
</div>
