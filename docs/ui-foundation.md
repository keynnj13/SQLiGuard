# SQLiGuard UI Foundation

The shared visual and accessibility foundation for SQLiGuard's Blade pages: P6-0 established it, and P6-1 rebuilt it around the official SQLiGuard logo. It extends the existing Bootstrap 5 and Vite setup. It adds no packages, fonts, icon libraries, Sass or CDN assets.

## Where it lives

| File | Purpose |
|---|---|
| `public/images/branding/sqliguard-logo.png` | The official logo (300 × 300 PNG), used exactly as supplied |
| `public/images/branding/sqliguard-mark.png` | The shield only: a pixel-exact 168 × 168 crop of the official logo (region x 66–233, y 31–198), with no scaling, redrawing or recolouring. Also the favicon |
| `resources/css/app.css` | Imports Bootstrap, then defines the `--sg-*` tokens and the rules that apply them |
| `resources/js/app.js` | Bootstrap's JavaScript and the show/hide password button. It never imports Chart.js |
| `resources/js/dashboard.js` | Dashboard-only Vite entry (P5-C): registers Chart.js bar charts and draws them from the page's chart data |
| `resources/views/dashboards/partials/analytics.blade.php` | The shared "Comparison analytics" section of the student and administrator dashboards (P5-C) |
| `resources/views/components/layouts/app.blade.php` | Application layout: skip link, branded header and navigation, lab warning, `main#main-content`, footer |
| `resources/views/components/layouts/error.blade.php` | Standalone layout for HTTP error pages (no authenticated navigation, no database access) |
| `resources/views/components/brand-logo.blade.php` | `<x-brand-logo>`: the full official logo |
| `resources/views/components/brand-mark.blade.php` | `<x-brand-mark>`: the compact shield mark on a white tile |
| `resources/views/components/icon.blade.php` | `<x-icon name="…">`: small decorative inline-SVG line icons |
| `resources/views/components/page-header.blade.php` | `<x-page-header>`: the page's `<h1>`, an optional description and an optional action area |
| `resources/views/components/status-badge.blade.php` | `<x-status-badge>`: short status labels |

`BrandingTest` checks the logo's SHA-256 (`b149762322a6…`), its 300 × 300 size, and that every pixel of the mark matches the original region.

## Brand palette

Taken from the official logo:

| Token | Hex | Use |
|---|---|---|
| `--sg-color-navy` | `#0B2545` | Brand identity, headings, navigation, primary buttons, code-block background |
| `--sg-color-shield` | `#183664` | Secondary dark surfaces: navigation gradient, login branding panel, Administration menu |
| `--sg-color-teal` | `#12A594` | Decorative only: accents, top edges, navigation underline, icons. Never a background for white text (3.07:1) |
| `--sg-color-teal-deep` | `#08796E` | Accessible interactive teal: links, the `btn-accent` button, focus rings, secure labels |
| `--sg-color-mint` | `#E8F6F3` | Secure-state and feature backgrounds |
| `--sg-color-mist` | `#F3F6FA` | Page background |
| White | `#FFFFFF` | Cards, forms, content surfaces |
| `--sg-color-soft-border` | `#DCE5ED` | Dividers and card borders (decorative) |

Semantic colours, kept distinct from the brand teal:

| Token | Hex | Use |
|---|---|---|
| `--sg-color-success` | `#1E7B3A` | Success states (deep green) |
| `--sg-color-warning*` | `#F59E0B` / text `#7A3E00` / bg `#FFF4E0` / border `#B86E00` | Vulnerable Mode and the lab warning (amber) |
| `--sg-color-danger` | `#B42318` | Errors and destructive actions |
| `--sg-color-info` | `#1D5FBF` | Information |
| `--sg-color-text` / `-muted` | `#102238` / `#52606D` | Body and secondary text |
| `--sg-color-control-border` | `#7C8B9C` | Form-control borders (3.48:1). Soft Border is only 1.27:1, so it is not used for controls |

Code blocks (query previews) use light text `#E6EEF7` on navy. The user's injected characters are highlighted navy on `#FFD27A`, and secure placeholders use `#5FD3C4`.

### Contrast

Every text pair was calculated with the WCAG 2.x formula during P6-1:

| Pair type | Required | Result |
|---|---|---|
| Normal text | 4.5:1 | Lowest used is 4.76:1 (deep teal on mint) |
| Control borders and focus rings | 3:1 | Control border 3.48:1; deep-teal focus ring 5.29:1; light focus ring on navy 8.50:1 |

When you change a colour token, recheck its pairs.

## How the tokens reach Bootstrap

Bootstrap is imported as a compiled stylesheet, so changing a Sass variable is not possible, and changing a root `--bs-*` variable recolours only what the compiled CSS reads through `var()`.

- **Remapped root variables:** body font, text, headings, links, the `primary`, `secondary`, `success`, `danger` and `info` colours (including their `-rgb` forms), borders, radii, the code colour and form-validation colours.
- **Explicit overrides:** buttons, focus, the navbar, dropdowns, `nav-pills`, pagination, alerts and badges have fixed colours in the compiled CSS. `app.css` overrides their component-level variables (for example `--bs-btn-bg`) or the rules themselves.

Use `--sg-*` tokens in new CSS. Do not add new hex values in views.

**Typography:** a system font stack (Segoe UI Variable, Segoe UI, system-ui…), so no font is downloaded. The type scale runs from `--sg-font-size-xs` to `--sg-font-size-display`.

## Components

**`<x-brand-logo>`** (`framed` for a white rounded container on dark or tinted backgrounds): renders the original file with `width="300" height="300"` and the alt text "SQLiGuard — Web Input Security Demonstrator". The size comes from a CSS class; `aspect-ratio: 1/1` keeps the proportions. Used on the login page and the home page.

**`<x-brand-mark size="sm|lg" :decorative="…">`**: the shield on a white tile. Use `decorative` when the adjacent text already says "SQLiGuard" (navigation, footer), so screen readers do not hear the name twice. Used in the navigation, footer, dashboards and error pages.

**`<x-page-header>`**: use it once per page instead of a hand-written `<h1>`. The `<h1>` is rendered as `class="h3 mb-1"` with a description and `class="h3 mb-0"` without one; some tests rely on this markup.

**`<x-status-badge tone="…">`**: one of `success`, `danger`, `warning`, `info`, `primary` or `neutral`. The label text carries the meaning.

**`<x-icon name="…">`**: decorative only (`aria-hidden`), always next to text.

**`<x-layouts.error code="404" title="Page not found">`**: used by `errors/{403,404,419,429,500}`. The 500 page passes `:lab-warning="false"`, because the lab warning reads the database.

## Patterns

| Pattern | Classes |
|---|---|
| Vulnerable Mode | `sg-mode sg-mode--vulnerable` (amber edge and header) and the tag `sg-mode-tag--vulnerable` ("Intentionally unsafe") |
| Secure Mode | `sg-mode sg-mode--secure` (teal edge, mint header) and the tag `sg-mode-tag--secure` ("Parameterized") |
| Payload classification | `sg-analysis`, a neutral panel, so it is never mistaken for the protection |
| Destructive actions | `sg-card-danger` (the lab data reset) |
| Cards | `sg-card-accent` adds a teal top edge |
| Query previews | `sg-code` |
| Login | `sg-auth` split screen. Below 768px the branding panel stacks above the form and keeps only the logo, name and tagline |

## Dashboard analytics (P5-C)

Both dashboards include `dashboards/partials/analytics.blade.php` after their link sections, under the section title "Comparison analytics". The figures and their definitions are in `docs/architecture.md` section 12.

| Pattern | Classes | Notes |
|---|---|---|
| Period selector | `nav nav-pills sg-period-nav` | Last 7 days, Last 30 days, All time. The current period is the active pill with `aria-current="page"` |
| Summary figures | `sg-stat` with `sg-stat__label`, `sg-stat__value` (`--small` for dates) and `sg-stat__note` | A surface card with a teal top edge. The label is always text; the note explains the figure, for example "4 of 9 compared runs" |
| Chart areas | `sg-chart` | A fixed-height (16rem) `aria-hidden` wrapper around one `<canvas>`. Every chart has an adjacent data table with a caption and the same figures |
| Activity table | `sg-activity-table` inside a `<details>` element | Scrolls vertically at 18rem |
| Analytics tables | `table table-sm` inside `table-responsive` | Header cells may wrap (`.sg-analytics .table > thead th`), so the tables fit their cards on desktop; on phones they scroll inside the card, never the page |
| Subtotal rows | `sg-subtotal` | Bold, on the mist background |
| Empty states | `card sg-empty-state` | Dashed border: "No comparisons have been recorded yet." or "No comparisons in the selected period." |
| Unavailable | `alert alert-warning` with `role="status"` | The fixed notice "Summaries are temporarily unavailable." |

**Chart script.** `resources/js/dashboard.js` is a separate Vite entry, bundled locally with Chart.js (no CDN). The partial loads it with `@vite` only when there are figures to chart, so no other page, and no empty dashboard, downloads Chart.js. It reads the chart data from `<script type="application/json" id="sg-dashboard-chart-data">`, which holds fixed labels and aggregate counts only. Chart colours come from the tokens: `--sg-color-danger` (Different results), `--sg-color-success` (Same results), `--sg-color-neutral` (Not compared) and `--sg-color-teal-deep` (activity). Each chart has a legend or a single labelled series, and its table carries the same meaning in text.

**Without JavaScript.** If the script fails or JavaScript is off, the summary figures and every table remain; only the chart areas stay empty.

## Accessibility conventions

- **Skip link and main landmark:** every layout starts with a skip link to `#main-content`, which is the `<main>` element (`tabindex="-1"`).
- **Focus:** keep visible focus. Never remove `outline` without an equally visible replacement. The ring is deep teal on light surfaces and light teal (`#5FD3C4`) inside the dark header.
- **Current page:** mark it with `aria-current="page"`. The Administration menu button gets the visually hidden text "(current section)".
- **Administrator links:** keep each one in its own `@can` check. The Administration menu renders only when at least one of its links is allowed.
- **Form errors:** link each message to its field with `aria-describedby` and `aria-invalid`, as on the login and lab-reset forms.
- **Password toggle:** the show/hide button is rendered `hidden` and revealed by JavaScript, so the field works without it. It uses `aria-controls` and `aria-pressed`, and leaves focus on the button.
- **Live regions:**
  - Use `role="status"` for confirmations and notices.
  - Use `role="alert"` only for errors the user must act on.
  - The lab warning is `role="note"`.
- **Motion:** only a short shadow change on hover and a short chart animation are added. Under `prefers-reduced-motion: reduce`, all transitions and animations are removed, and `dashboard.js` draws the charts without animation.
