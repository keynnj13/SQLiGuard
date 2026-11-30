@props(['framed' => false])
{{--
    The official SQLiGuard logo (public/images/branding/sqliguard-logo.png),
    shown exactly as supplied: never redrawn, recoloured, cropped or stretched.
    Its width is set by the caller's class; the height follows the original
    square proportions. `framed` places it in a white rounded container for
    dark backgrounds.
--}}
@if ($framed)
    <span class="sg-brand-frame">
        <img src="{{ asset('images/branding/sqliguard-logo.png') }}" width="300" height="300"
             alt="SQLiGuard — Web Input Security Demonstrator" {{ $attributes->class(['sg-brand-logo']) }}>
    </span>
@else
    <img src="{{ asset('images/branding/sqliguard-logo.png') }}" width="300" height="300"
         alt="SQLiGuard — Web Input Security Demonstrator" {{ $attributes->class(['sg-brand-logo']) }}>
@endif
