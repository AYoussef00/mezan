<?php

use App\Support\UserCompany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public function currentCompany(): ?array
    {
        $company = Auth::user()->currentCompany;

        return $company ? [
            'id' => $company->id,
            'name' => $company->name,
            'display_name' => $company->brandDisplayName(),
            'slug' => $company->slug,
            'initials' => $company->brandInitials(),
            'logo_url' => $company->logoUrl(),
            'text_color' => $company->brandTextColor(),
            'bg_color' => $company->brandBackgroundColor(),
        ] : null;
    }

    /**
     * @return Collection<int, UserCompany>
     */
    public function companies(): Collection
    {
        return Auth::user()->toUserCompanies(includeCurrent: true);
    }
}; ?>

@php
    $current = $this->currentCompany();
    $logo = (string) config('brand.logo');
    $logoDark = (string) config('brand.logo_dark');
@endphp
<div class="mizan-company-switcher w-full min-w-0" data-test="company-switcher">
    {{-- Full-width MIZAN wordmark above the company name --}}
    <a
        href="{{ route('dashboard') }}"
        wire:navigate
        class="mizan-company-switcher__brand mb-2 block w-full in-data-flux-sidebar-collapsed-desktop:hidden"
        aria-label="{{ config('app.name', 'MIZAN') }}"
    >
        @if ($logoDark !== '')
            <img src="{{ $logo }}" alt="{{ config('app.name', 'MIZAN') }}" class="mizan-company-switcher__logo dark:hidden" />
            <img src="{{ $logoDark }}" alt="{{ config('app.name', 'MIZAN') }}" class="mizan-company-switcher__logo hidden dark:block" />
        @else
            <img src="{{ $logo }}" alt="{{ config('app.name', 'MIZAN') }}" class="mizan-company-switcher__logo" />
        @endif
    </a>

    {{-- Collapsed desktop: square mark only --}}
    <a
        href="{{ route('dashboard') }}"
        wire:navigate
        class="mb-2 hidden size-10 items-center justify-center in-data-flux-sidebar-collapsed-desktop:flex"
        aria-label="{{ config('app.name', 'MIZAN') }}"
    >
        <img
            src="{{ file_exists(public_path('logo/mizan-mark.png')) ? '/logo/mizan-mark.png' : $logo }}"
            alt="{{ config('app.name', 'MIZAN') }}"
            class="size-8 object-contain"
        />
    </a>

    <flux:dropdown position="bottom" align="start">
        <flux:button
            variant="ghost"
            class="group h-auto! w-full justify-start px-2! py-1.5! in-data-flux-sidebar-collapsed-desktop:justify-center in-data-flux-sidebar-collapsed-desktop:px-2!"
            data-test="company-switcher-trigger"
        >
            <span class="min-w-0 flex-1 text-start in-data-flux-sidebar-collapsed-desktop:hidden">
                <span class="block truncate text-sm font-semibold leading-tight text-zinc-900 dark:text-white">
                    {{ $current['display_name'] ?? __('Select company') }}
                </span>
            </span>
            <span
                class="hidden size-8 shrink-0 items-center justify-center overflow-hidden rounded-md text-[10px] font-semibold in-data-flux-sidebar-collapsed-desktop:flex"
                style="background-color: {{ $current['bg_color'] ?? '#0b1f2a' }}; color: {{ $current['text_color'] ?? '#ffffff' }};"
            >
                @if (! empty($current['logo_url']))
                    <img src="{{ $current['logo_url'] }}" alt="" class="size-full object-contain" />
                @else
                    {{ $current['initials'] ?? 'M' }}
                @endif
            </span>
            <flux:icon
                name="chevrons-up-down"
                variant="micro"
                class="ms-auto size-4 shrink-0 text-zinc-400 in-data-flux-sidebar-collapsed-desktop:hidden"
            />
        </flux:button>

        <flux:menu class="min-w-56">
            <flux:menu.heading>{{ __('Organizations') }}</flux:menu.heading>

            @foreach ($this->companies() as $company)
                @if ($company->isCurrent)
                    <flux:menu.item class="cursor-pointer" data-test="company-switcher-item">
                        <div class="flex w-full items-center justify-between">
                            <span>{{ $company->displayName }}</span>
                            <flux:icon name="check" class="size-4" />
                        </div>
                    </flux:menu.item>
                @else
                    {{-- A native form, not a Livewire action: a window.open() after the round trip gets popup-blocked. --}}
                    <form method="POST" action="{{ route('companies.switch', $company->slug) }}" target="_blank" rel="noopener">
                        @csrf
                        <input type="hidden" name="from" value="{{ $current['slug'] ?? '' }}" />
                        <flux:menu.item
                            type="submit"
                            icon:trailing="arrow-top-right-on-square"
                            class="cursor-pointer"
                            data-test="company-switcher-item"
                        >
                            {{ $company->displayName }}
                        </flux:menu.item>
                    </form>
                @endif
            @endforeach

            <flux:menu.separator />

            <flux:menu.item icon="plus" class="cursor-pointer" :href="route('companies.setup')" wire:navigate data-test="company-switcher-new-company">
                {{ __('New organization') }}
            </flux:menu.item>
        </flux:menu>
    </flux:dropdown>
</div>
