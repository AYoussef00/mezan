<div class="max-w-md">
    <div class="flex items-end gap-2">
        <div class="min-w-0 flex-1">
            <flux:input wire:model="barcode" wire:keydown.enter.prevent="scanBarcode"
                :label="__('purchase_stock.barcode')" autocomplete="off" data-test="purchase-barcode" />
        </div>
        <flux:button type="button" wire:click="scanBarcode" wire:loading.attr="disabled" wire:target="scanBarcode">
            {{ __('purchase_stock.scan') }}
        </flux:button>
    </div>
    <flux:error name="warehouse_id" />
    <flux:error name="lines" />
</div>
