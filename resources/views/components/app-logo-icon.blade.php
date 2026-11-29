@php
    $logo = (string) config('brand.logo');
    $logoDark = (string) (config('brand.logo_dark') ?: '');
    $alt = config('app.name', 'MIZAN');
@endphp

@if ($logoDark !== '' && $logoDark !== $logo)
    <img src="{{ $logo }}" alt="{{ $alt }}" {{ $attributes->class('dark:!hidden') }} />
    <img src="{{ $logoDark }}" alt="{{ $alt }}" {{ $attributes->class('!hidden dark:!block') }} />
@else
    <img src="{{ $logo }}" alt="{{ $alt }}" {{ $attributes }} />
@endif
