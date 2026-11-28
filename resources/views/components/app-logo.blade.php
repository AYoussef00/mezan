@props([
    'sidebar' => false,
])

@php
    $company = auth()->user()?->currentCompany;
    $appName = (string) config('app.name', 'MIZAN');
    $brandName = $company?->brandDisplayName() ?? $appName;
    $logoUrl = $company?->logoUrl();
    // Square mark fits the Flux brand slot; full wordmark is used via <x-app-logo-icon>.
    $platformMark = file_exists(public_path('logo/mizan-mark.png'))
        ? '/logo/mizan-mark.png'
        : (string) config('brand.logo');
    $initials = $company?->brandInitials() ?? 'M';
    $textColor = $company?->brandTextColor() ?? '#ffffff';
    $bgColor = $company?->brandBackgroundColor() ?? '#000000';
@endphp

@if ($sidebar)
    <flux:sidebar.brand :name="$brandName" {{ $attributes }}>
        <x-slot
            name="logo"
            class="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-md"
            style="background-color: {{ $company ? $bgColor : 'transparent' }}; color: {{ $textColor }};"
        >
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $brandName }}" class="size-full object-contain" />
            @elseif ($company)
                <span class="text-xs font-semibold leading-none">{{ $initials }}</span>
            @else
                <img src="{{ $platformMark }}" alt="{{ $appName }}" class="size-full object-contain" />
            @endif
        </x-slot>
    </flux:sidebar.brand>
@else
    <flux:brand :name="$brandName" {{ $attributes }}>
        <x-slot
            name="logo"
            class="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-md"
            style="background-color: {{ $company ? $bgColor : 'transparent' }}; color: {{ $textColor }};"
        >
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $brandName }}" class="size-full object-contain" />
            @elseif ($company)
                <span class="text-xs font-semibold leading-none">{{ $initials }}</span>
            @else
                <img src="{{ $platformMark }}" alt="{{ $appName }}" class="size-full object-contain" />
            @endif
        </x-slot>
    </flux:brand>
@endif
