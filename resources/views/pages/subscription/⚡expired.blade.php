<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.onboarding'), Title('Subscription expired')] class extends Component {
    public function mount(): void
    {
        abort_unless(auth()->check(), 404);

        if (! auth()->user()?->subscriptionRequiresRenewal()) {
            $this->redirect(route('home'), navigate: true);
        }
    }
}; ?>

<div class="mx-auto flex min-h-[70vh] max-w-lg flex-col items-center justify-center px-5 py-16 text-center">
    <div class="w-full rounded-2xl border border-border bg-card p-8 shadow-sm">
        <div class="mx-auto mb-5 grid size-14 place-items-center rounded-full bg-amber-500/10 text-amber-700 dark:text-amber-400">
            <flux:icon name="clock" class="size-7" />
        </div>

        @if (auth()->user()?->subscription_plan_id === null)
            <flux:heading size="xl" level="1">{{ __('Your account is awaiting activation') }}</flux:heading>
            <flux:subheading class="mt-3 leading-7">
                {{ __('Thanks for signing up. Please contact support to activate your account and start using the platform.') }}
            </flux:subheading>
        @else
            <flux:heading size="xl" level="1">{{ __('Your trial or subscription has ended') }}</flux:heading>
            <flux:subheading class="mt-3 leading-7">
                {{ __('Access to MEZAN is paused. Please contact support to renew your account and continue using the platform.') }}
            </flux:subheading>
        @endif

        @if ($plan = auth()->user()?->subscriptionPlan)
            <div class="mt-6 rounded-xl border border-border bg-muted/40 px-4 py-3 text-start text-sm">
                <div class="font-semibold text-foreground">{{ __('Last plan') }}: {{ $plan->name }}</div>
                @if (auth()->user()?->subscription_ends_at)
                    <div class="mt-1 text-muted-foreground">
                        {{ __('Ended on :date', ['date' => auth()->user()->subscription_ends_at->timezone(config('app.timezone'))->isoFormat('LL')]) }}
                    </div>
                @endif
            </div>
        @endif

        <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-center">
            <flux:button variant="primary" href="mailto:{{ config('mail.from.address', 'hello@mezan.sa') }}?subject={{ rawurlencode(__('Renew my MEZAN account')) }}">
                {{ __('Contact support') }}
            </flux:button>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button type="submit" variant="ghost" class="w-full">{{ __('Log out') }}</flux:button>
            </form>
        </div>
    </div>
</div>
