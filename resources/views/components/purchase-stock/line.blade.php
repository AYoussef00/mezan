@props(['index', 'line', 'warehouses', 'credit' => false])
<div class="mt-2 space-y-2">
    @if ($credit)
        <flux:checkbox wire:model.live="lines.{{ $index }}.returns_stock"
            :label="__('purchase_stock.returns_stock')" data-test="returns-stock" />
    @endif
    @if (! $credit || ($line['returns_stock'] ?? true))
        <flux:select wire:model="lines.{{ $index }}.warehouse_id" size="sm" data-test="purchase-warehouse"
            :label="__('purchase_stock.warehouse')"
            :disabled="!empty($line['warehouse_id']) && (!empty($line['purchase_order_line_id']) || !empty($line['source_bill_line_id']))">
            <flux:select.option value="">{{ __('purchase_stock.choose_warehouse') }}</flux:select.option>
            @foreach ($warehouses as $warehouse)
                <flux:select.option :value="$warehouse->id">{{ $warehouse->code }} — {{ $warehouse->name }}</flux:select.option>
            @endforeach
        </flux:select>
    @else
        <flux:text size="sm">{{ __('purchase_stock.financial_only') }}</flux:text>
    @endif
    <flux:error name="lines.{{ $index }}.source_bill_line_id" />
    <flux:error name="lines.{{ $index }}.purchase_order_line_id" />
</div>
