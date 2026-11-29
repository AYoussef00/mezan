@props([
    'light' => false,
    'mark' => false,
])

@php
    $classes = (string) $attributes->get('class', '');

    $height = match (true) {
        str_contains($classes, 'mizan-auth-cloud__logo') => '1.3rem',
        str_contains($classes, 'mizan-company-switcher__logo--collapsed') => '1.55rem',
        str_contains($classes, 'mizan-company-switcher__logo') => '2.1rem',
        str_contains($classes, 'mizan-wordmark--header') => 'clamp(1.72rem, 1.48rem + 0.9vw, 2.35rem)',
        $mark => '1.25rem',
        default => '1.2rem',
    };

    $wrapperStyle = 'display:inline-flex;align-items:center;height:'.$height.';line-height:1;';
    $imageStyle = 'display:block;height:100%;width:auto;max-width:none;'.($light ? 'filter:brightness(0) invert(1);' : '');
@endphp

<span
    {{ $attributes->class([
        'mizan-wordmark',
        'mizan-wordmark--mark' => $mark,
        'mizan-wordmark--light' => $light,
    ])->merge([
        'style' => $wrapperStyle,
    ]) }}
>
    <img
        src="/logo/mezan-wordmark-v3.png"
        alt="mezan"
        width="1024"
        height="341"
        class="mizan-wordmark__image"
        style="{{ $imageStyle }}"
    >
</span>
