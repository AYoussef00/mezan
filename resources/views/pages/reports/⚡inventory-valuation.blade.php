<?php

use App\Concerns\HasCustomReportHeader;
use App\Services\Reporting\HasInventorySnapshot;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Inventory Valuation')] class extends Component {
    use HasCustomReportHeader, HasInventorySnapshot;

    protected function valuation(): bool
    {
        return true;
    }
}; ?>

<section class="w-full space-y-5">
    @php($report = $this->report)
    <x-reports.control-bar
        :title="$this->effectiveTitle(__('inventory_reports.valuation_title'))"
        :subtitle="__('inventory_reports.valuation_intro', ['method' => __('inventory_reports.'.($company->costing_method?->value ?? 'weighted_average')), 'currency' => $company->currency_code])"
        mode="none"
        :exports="['csv']"
        :exports-disabled="! $report['item_count'] && $report['transit']->isEmpty()"
        :title-editable="true"
    />
    @include('pages.reports.inventory-snapshot', ['report' => $report, 'valuation' => true, 'dashboard' => false])

    @if ($report['ledger_cents'] !== null)
        <section class="space-y-3 rounded-xl border border-border p-4" data-test="inventory-reconciliation">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">{{ __('inventory_reports.reconciliation') }}</flux:heading>
                <flux:badge :color="$report['difference_cents'] === 0 ? 'green' : 'amber'">
                    {{ __('inventory_reports.'.($report['difference_cents'] === 0 ? 'matched' : 'review')) }}
                </flux:badge>
            </div>
            <dl class="grid gap-4 sm:grid-cols-3">
                @foreach (['ledger' => 'ledger', 'total_value' => 'total', 'difference' => 'difference'] as $field => $label)
                    <div>
                        <dt class="text-sm text-muted-foreground">{{ __('inventory_reports.'.$label) }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums"><bdi dir="ltr">{{ number_format($report[$field.'_cents'] / 100, 2) }}</bdi></dd>
                    </div>
                @endforeach
            </dl>
            <flux:text>{{ __('inventory_reports.reconcile_note') }}</flux:text>
        </section>
    @elseif ($report['can_cost'])
        <flux:text>{{ __('inventory_reports.full_scope') }}</flux:text>
    @endif
</section>
