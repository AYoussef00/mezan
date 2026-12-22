@props([
    'light' => false,
    'mark' => false,
])

@php
    $classes = (string) $attributes->get('class', '');

    $height = match (true) {
        str_contains($classes, 'mezan-auth-cloud__logo') => '1.3rem',
        str_contains($classes, 'mezan-company-switcher__logo--collapsed') => '1.55rem',
        str_contains($classes, 'mezan-company-switcher__logo') => '2.1rem',
        str_contains($classes, 'mezan-qnav__wordmark') => 'clamp(2rem, 1.6rem + 1.2vw, 2.9rem)',
        str_contains($classes, 'mezan-wordmark--header') => 'clamp(1.72rem, 1.48rem + 0.9vw, 2.35rem)',
        $mark => '1.25rem',
        default => '1.2rem',
    };

    // Colored mezan mark: Ink letters on light grounds, cream on dark.
    // Never CSS-invert — that would wreck the mint→gold "z".
    // Collapsed / icon slots use the standalone z + gold tittle.
    $src = $mark
        ? (string) config('brand.logo_mark', '/logo/mezan-mark-z.png')
        : ($light
            ? (string) config('brand.logo_dark', '/logo/mezan-wordmark-v4-on-dark.png')
            : (string) config('brand.logo', '/logo/mezan-wordmark-v4.png'));

    $imgW = $mark ? 116 : 818;
    $imgH = $mark ? 185 : 305;

    $wrapperStyle = 'display:inline-flex;align-items:center;height:'.$height.';line-height:1;';
    $imageStyle = 'display:block;height:100%;width:auto;max-width:none;';
@endphp

<span
    {{ $attributes->class([
        'mezan-wordmark',
        'mezan-wordmark--mark' => $mark,
        'mezan-wordmark--light' => $light,
    ])->merge([
        'style' => $wrapperStyle,
    ]) }}
>
    <img
        src="{{ $src }}"
        alt="mezan"
        width="{{ $imgW }}"
        height="{{ $imgH }}"
        class="mezan-wordmark__image"
        style="{{ $imageStyle }}"
    >
</span>
