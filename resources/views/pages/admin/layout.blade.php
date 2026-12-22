@props(['heading' => '', 'subheading' => '', 'contentClass' => 'max-w-4xl'])

@php
    $openTicketCount = \App\Models\SupportTicket::query()->where('status', \App\Enums\SupportTicketStatus::Open)->count();
    $newInterestRequestCount = \App\Models\InterestRequest::newCount();
@endphp

<section class="w-full">
    <div class="relative mb-6 w-full">
        <flux:heading size="xl" level="1">{{ __('Site Admin') }}</flux:heading>
        <flux:subheading size="lg" class="mb-6">{{ __('Platform-wide controls and directory. Visible only to site admins.') }}</flux:subheading>
        <flux:separator variant="subtle" />
    </div>

    <div class="flex items-start max-md:flex-col">
        <div class="me-10 w-full pb-4 md:w-[220px]">
            <flux:navlist aria-label="{{ __('Site admin') }}">
                <flux:navlist.item icon="home" :href="route('admin.dashboard')" :current="request()->routeIs('admin.dashboard')" wire:navigate>{{ __('Overview') }}</flux:navlist.item>
                <flux:navlist.item icon="shield-exclamation" :href="route('admin.security')" :current="request()->routeIs('admin.security')" wire:navigate>{{ __('Security') }}</flux:navlist.item>
                <flux:navlist.item icon="adjustments-horizontal" :href="route('admin.settings')" :current="request()->routeIs('admin.settings')" wire:navigate>{{ __('Feature toggles') }}</flux:navlist.item>
                <flux:navlist.item icon="envelope" :href="route('admin.mail')" :current="request()->routeIs('admin.mail')" wire:navigate>{{ __('Email') }}</flux:navlist.item>
                <flux:navlist.item icon="users" :href="route('admin.users')" :current="request()->routeIs('admin.users')" wire:navigate>{{ __('Users') }}</flux:navlist.item>
                <flux:navlist.item icon="credit-card" :href="route('admin.plans')" :current="request()->routeIs('admin.plans')" wire:navigate>{{ __('Subscriptions') }}</flux:navlist.item>
                <flux:navlist.item
                    icon="inbox"
                    :href="route('admin.requests')"
                    :current="request()->routeIs('admin.requests')"
                    :badge="$newInterestRequestCount > 0 ? $newInterestRequestCount : null"
                    badge-color="red"
                    badge:variant="solid"
                    badge:class="!inline-flex !h-5 !min-w-5 !items-center !justify-center !rounded-full !px-1.5"
                    wire:navigate
                    data-test="admin-nav-requests"
                >{{ __('Requests') }}</flux:navlist.item>
                <flux:navlist.item icon="megaphone" :href="route('admin.campaigns')" :current="request()->routeIs('admin.campaigns')" wire:navigate data-test="admin-nav-campaigns">{{ __('campaigns.admin.nav') }}</flux:navlist.item>
                <flux:navlist.item icon="lifebuoy" :href="route('admin.support')" :current="request()->routeIs('admin.support*')" :badge="$openTicketCount > 0 ? $openTicketCount : null" badge-color="amber" wire:navigate>{{ __('Support') }}</flux:navlist.item>
                <flux:navlist.item icon="building-office-2" :href="route('admin.companies')" :current="request()->routeIs('admin.companies')" wire:navigate>{{ __('Companies') }}</flux:navlist.item>
            </flux:navlist>
        </div>

        <flux:separator class="md:hidden" />

        <div class="flex-1 self-stretch max-md:pt-6">
            <flux:heading>{{ $heading ?? '' }}</flux:heading>
            <flux:subheading>{{ $subheading ?? '' }}</flux:subheading>

            <div class="mt-5 w-full {{ $contentClass }}">
                {{ $slot }}
            </div>
        </div>
    </div>
</section>
