<div class="max-w-md">
    <div class="flex items-end gap-2">
        <flux:input wire:model="barcode" wire:keydown.enter.prevent="scanBarcode" autocomplete="off"
            :aria-label="__('sales_stock.barcode')" :placeholder="__('sales_stock.barcode')" data-test="sales-barcode" />
        <flux:button type="button" wire:click="scanBarcode" wire:loading.attr="disabled" wire:target="scanBarcode">
            {{ __('sales_stock.add') }}
        </flux:button>
    </div>
    <flux:error name="barcode" />
</div>
