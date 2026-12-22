<?php

use App\Concerns\HasCustomReportHeader;
use App\Services\Reporting\HasInventorySnapshot;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Inventory Stock Status')] class extends Component {
    use HasCustomReportHeader, HasInventorySnapshot;
}; ?>

<section class="w-full space-y-5">
    <x-reports.control-bar
        :title="$this->effectiveTitle(__('inventory_reports.stock_title'))"
        :subtitle="__('inventory_reports.stock_intro')"
        mode="none"
        :exports="['csv']"
        :exports-disabled="! $this->report['item_count'] && $this->report['transit']->isEmpty()"
        :title-editable="true"
    />
    @include('pages.reports.inventory-snapshot', ['report' => $this->report, 'valuation' => false, 'dashboard' => false])
</section>
