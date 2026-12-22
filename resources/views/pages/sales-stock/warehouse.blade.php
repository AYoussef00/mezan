@if ($this->stockItemIds->contains($line['item_id'] ?? null))
    @php
        $selected = ($line['warehouse_id'] ?? null) ?: $this->defaultSalesWarehouseId;
        $default = $this->salesWarehouses->get($this->defaultSalesWarehouseId);
    @endphp
    <div class="mt-2 space-y-1">
        <label class="block text-xs font-medium text-muted-foreground" for="sales-warehouse-{{ $i }}">
            {{ __('sales_stock.warehouse') }}
        </label>
        <select id="sales-warehouse-{{ $i }}" wire:model.live="lines.{{ $i }}.warehouse_id"
            data-test="line-warehouse" @disabled(! empty($line['sales_order_line_id']) && ! empty($line['warehouse_id']))
            class="w-full min-w-36 rounded-lg border border-border bg-background px-2 py-1.5 text-sm focus:ring-2 focus:ring-primary disabled:opacity-70">
            <option value="">{{ $default ? __('sales_stock.default', ['code' => $default->code]) : __('warehouses.required') }}</option>
            @foreach ($this->salesWarehouses as $warehouse)
                <option value="{{ $warehouse->id }}">{{ $warehouse->code }} — {{ $warehouse->name }}</option>
            @endforeach
        </select>
        @if ($this->salesWarehouses->isEmpty() || ($selected && ! $this->salesWarehouses->has($selected)))
            <div class="text-xs text-red-600">{{ __('sales_stock.unavailable') }}</div>
        @elseif ($selected && empty($line['return_to_stock']))
            <div class="text-xs text-muted-foreground" data-test="line-available">
                {{ __('sales_stock.available', ['qty' => $this->warehouseAvailability[$selected][$line['item_id']] ?? '0']) }}
            </div>
        @endif
        <flux:error name="lines.{{ $i }}.warehouse_id" />
    </div>
@endif
