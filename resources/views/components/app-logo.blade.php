@props([
    'sidebar' => false,
])

@php
    $company = auth()->user()?->currentCompany;
    $appName = (string) config('app.name', 'MEZAN');
    $brandName = $company?->brandDisplayName() ?? $appName;
    $logoUrl = $company?->logoUrl();
    $initials = $company?->brandInitials() ?? 'M';
    $textColor = $company?->brandTextColor() ?? '#ffffff';
    $bgColor = $company?->brandBackgroundColor() ?? '#000000';
@endphp

@if ($sidebar)
    <flux:sidebar.brand :name="$brandName" {{ $attributes }}>
        <x-slot
            name="logo"
            @class([
                'flex items-center justify-center overflow-hidden',
                'aspect-square size-8 rounded-md' => $company,
                'h-8 w-24 rounded-none' => ! $company,
            ])
            style="background-color: {{ $company ? $bgColor : 'transparent' }}; color: {{ $textColor }};"
        >
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $brandName }}" class="size-full object-contain" />
            @elseif ($company)
                <span class="text-xs font-semibold leading-none">{{ $initials }}</span>
            @else
                <x-brand-wordmark mark />
            @endif
        </x-slot>
    </flux:sidebar.brand>
@else
    <flux:brand :name="$brandName" {{ $attributes }}>
        <x-slot
            name="logo"
            @class([
                'flex items-center justify-center overflow-hidden',
                'aspect-square size-8 rounded-md' => $company,
                'h-8 w-24 rounded-none' => ! $company,
            ])
            style="background-color: {{ $company ? $bgColor : 'transparent' }}; color: {{ $textColor }};"
        >
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $brandName }}" class="size-full object-contain" />
            @elseif ($company)
                <span class="text-xs font-semibold leading-none">{{ $initials }}</span>
            @else
                <x-brand-wordmark mark />
            @endif
        </x-slot>
    </flux:brand>
@endif
