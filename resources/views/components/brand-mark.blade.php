@props(['size' => 'sm', 'decorative' => false])
{{--
    Compact SQLiGuard mark: the shield from the official logo
    (public/images/branding/sqliguard-mark.png, a pixel-exact crop of
    sqliguard-logo.png with no scaling or recolouring), on a white rounded
    tile so it reads on dark and light surfaces.

    - size: sm (navigation, footer) or lg (dashboards, error pages).
    - decorative: true when the adjacent text already names SQLiGuard, so
      screen readers do not announce the name twice.
--}}
<span {{ $attributes->class(['sg-brand-mark-tile', 'sg-brand-mark-tile--lg' => $size === 'lg']) }}>
    <img src="{{ asset('images/branding/sqliguard-mark.png') }}" width="168" height="168" class="sg-brand-mark"
         alt="{{ $decorative ? '' : 'SQLiGuard — Web Input Security Demonstrator' }}">
</span>
