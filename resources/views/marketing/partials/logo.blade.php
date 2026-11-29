@php
    $light = $light ?? false;
    $appName = (string) config('app.name', 'MIZAN');
    // Match login branding: dark wordmark on light surfaces, light wordmark on navy.
    $logo = $light
        ? (string) (config('brand.logo_dark') ?: config('brand.logo'))
        : (string) (config('brand.logo') ?: config('brand.logo_dark'));
@endphp

<img
    src="{{ $logo }}"
    alt="{{ $appName }}"
    class="h-10 w-auto max-w-[11rem] object-contain sm:h-11 sm:max-w-[13rem] {{ $light ? 'drop-shadow-[0_6px_18px_rgba(0,0,0,0.35)]' : '' }}"
/>
