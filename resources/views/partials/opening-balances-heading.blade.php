{{-- Shared workspace status and navigation. --}}
<div class="mb-6">
    <flux:heading size="xl" level="1">{{ __('Opening balances') }}</flux:heading>
    <flux:text class="mt-1">
        {{ __('Conversion date: :date.', ['date' => $obState->asOf()->format('F j, Y')]) }}
        @unless ($this->obReadOnly)
            {{ __('Trial balance, contact and bank drafts stay out of the books until you finalize on the Overview tab.') }}
        @endunless
    </flux:text>

    @if ($obState->isFinalized())
        <flux:callout icon="lock-closed" class="mt-4" data-test="ob-finalized-banner">
            <flux:callout.text>
                {{ __('Opening balances are finalized and read-only. Corrections require a separate transaction.') }}
            </flux:callout.text>
        </flux:callout>
    @elseif ($this->obReadOnly)
        <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4" data-test="ob-legacy-banner">
            <flux:callout.text>{{ __(\App\Models\OpeningBalanceState::LEGACY) }} {{ $obState->apply_error }}</flux:callout.text>
        </flux:callout>
    @endif

    <flux:navbar class="mt-4 -mb-px border-b border-zinc-200 dark:border-zinc-700">
        <flux:navbar.item :href="route('opening-balances.index', ['company' => $company->slug])" :current="request()->routeIs('opening-balances.index')" wire:navigate data-test="ob-tab-overview">{{ __('Overview') }}</flux:navbar.item>
        <flux:navbar.item :href="route('opening-balances.trial-balance', ['company' => $company->slug])" :current="request()->routeIs('opening-balances.trial-balance')" wire:navigate data-test="ob-tab-trial-balance">{{ __('Trial balance') }}</flux:navbar.item>
        <flux:navbar.item :href="route('opening-balances.receivables', ['company' => $company->slug])" :current="request()->routeIs('opening-balances.receivables')" wire:navigate data-test="ob-tab-receivables">{{ __('Customers (AR)') }}</flux:navbar.item>
        <flux:navbar.item :href="route('opening-balances.payables', ['company' => $company->slug])" :current="request()->routeIs('opening-balances.payables')" wire:navigate data-test="ob-tab-payables">{{ __('Vendors (AP)') }}</flux:navbar.item>
        <flux:navbar.item :href="route('opening-balances.cheques', ['company' => $company->slug])" :current="request()->routeIs('opening-balances.cheques')" wire:navigate data-test="ob-tab-cheques">{{ __('Outstanding cheques') }}</flux:navbar.item>
        <flux:navbar.item :href="route('opening-balances.deposits', ['company' => $company->slug])" :current="request()->routeIs('opening-balances.deposits')" wire:navigate data-test="ob-tab-deposits">{{ __('Deposits in transit') }}</flux:navbar.item>
    </flux:navbar>
</div>
