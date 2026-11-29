<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.onboarding'), Title('Account disabled')] class extends Component {
    // Guest-reachable: EnsureUserIsActive and the login pipeline send people
    // here after signing them out, so this page must not require auth.
}; ?>

@php
    $email = (string) config('seo.contact_email', config('mail.from.address', 'hello@mizan.sa'));
    $phone = (string) config('seo.contact_phone', '920000000');
@endphp

<div class="mx-auto flex min-h-[70vh] max-w-lg flex-col items-center justify-center px-5 py-16 text-center" data-test="account-disabled-page">
    <div class="w-full rounded-2xl border border-border bg-card p-8 shadow-sm">
        <div class="mx-auto mb-5 grid size-14 place-items-center rounded-full bg-red-500/10 text-red-700 dark:text-red-400">
            <flux:icon name="lock-closed" class="size-7" />
        </div>

        <flux:heading size="xl" level="1">{{ __('Your account is disabled') }}</flux:heading>
        <flux:subheading class="mt-3 leading-7">
            {{ __('This account cannot sign in right now. Please contact customer service so we can review your access and help you continue.') }}
        </flux:subheading>

        <div class="mt-6 space-y-2 rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm">
            @if ($phone !== '')
                <div>
                    <span class="text-muted-foreground">{{ __('Phone') }}:</span>
                    <a href="tel:{{ preg_replace('/\s+/', '', $phone) }}" class="ms-1 font-medium text-foreground" dir="ltr" data-test="account-disabled-phone">{{ $phone }}</a>
                </div>
            @endif
            @if ($email !== '')
                <div>
                    <span class="text-muted-foreground">{{ __('Email') }}:</span>
                    <a href="mailto:{{ $email }}" class="ms-1 font-medium text-foreground" dir="ltr" data-test="account-disabled-email">{{ $email }}</a>
                </div>
            @endif
        </div>

        <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-center">
            <flux:button variant="primary" href="mailto:{{ $email }}" data-test="account-disabled-contact">
                {{ __('Contact customer service') }}
            </flux:button>
            <flux:button variant="ghost" :href="route('login')" wire:navigate data-test="account-disabled-back-login">
                {{ __('Back to login') }}
            </flux:button>
        </div>
    </div>
</div>
