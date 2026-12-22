<?php

use App\Enums\Section;
use App\Services\Reporting\HasInventorySnapshot;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Inventory')] class extends Component {
    use HasInventorySnapshot;
}; ?>

<section class="w-full space-y-5">
    @php($member = auth()->user()?->companyMembership($company))
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('inventory_reports.inventory') }}</flux:heading>
            <flux:subheading>{{ __('inventory_reports.overview') }}</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($member?->canAccessSection(Section::Lists))
                <flux:button :href="route('lists.items', $company)" icon="plus">{{ __('inventory_reports.manage') }}</flux:button>
            @endif
            <flux:button :href="route('inventory.adjustments.index', $company)" icon="adjustments-horizontal" variant="primary">
                {{ __('inventory_reports.adjustments') }}
            </flux:button>
        </div>
    </header>
    <nav class="flex flex-wrap items-center gap-2 border-b border-border pb-4">
        @foreach (['warehouses' => 'building-storefront', 'transfers' => 'arrows-right-left', 'counts' => 'clipboard-document-check', 'barcodes' => 'qr-code'] as $page => $icon)
            <flux:button size="sm" variant="subtle" :icon="$icon" :href="route('inventory.'.$page.'.index', $company)">
                {{ __('inventory_reports.'.$page) }}
            </flux:button>
        @endforeach
        @if ($member?->canAccessSection(Section::Reports))
            <div class="flex flex-wrap gap-2 sm:ms-auto">
                <flux:button size="sm" :href="route('reports.inventory-stock-status', [$company, 'warehouse' => $warehouseId])">{{ __('inventory_reports.status') }}</flux:button>
                <flux:button size="sm" :href="route('reports.inventory-valuation', [$company, 'warehouse' => $warehouseId])">{{ __('inventory_reports.valuation') }}</flux:button>
            </div>
        @endif
    </nav>

    @include('pages.reports.inventory-snapshot', ['report' => $this->report, 'valuation' => false, 'dashboard' => true])
</section>
