<?php

namespace App\Livewire\Concerns;

use App\Services\Inventory\BarcodeResolver;
use App\Services\Inventory\WarehouseAccess;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

trait InteractsWithPurchaseStock
{
    public string $barcode = '';

    #[Computed]
    public function purchaseWarehouses(): Collection
    {
        return WarehouseAccess::visible($this->company)
            ->filter(fn ($warehouse) => WarehouseAccess::can($this->company, $warehouse->id, self::WAREHOUSE_ABILITY));
    }

    #[Computed]
    public function trackedPurchaseItems(): Collection
    {
        return $this->itemOptions->where('track_inventory', true)->keyBy('id');
    }

    public function scanBarcode(): void
    {
        $this->resetErrorBag('barcode');
        $this->validate(['barcode' => ['required', 'string', 'max:255']]);
        $scan = BarcodeResolver::resolve($this->company->id, $this->barcode);
        $this->barcode = '';
        if (! $scan) {
            $this->addError('barcode', __('purchase_stock.unknown_barcode'));

            return;
        }

        // Only combine adjacent scans. Never merge across warehouses, source
        // documents or a financial-only credit.
        $i = array_key_last($this->lines);
        $last = $this->lines[$i] ?? [];
        if ((int) ($last['item_id'] ?? 0) === $scan['item_id']
            && empty($last['purchase_order_line_id']) && empty($last['source_bill_line_id'])
            && ($last['returns_stock'] ?? true) && is_numeric($last['quantity'])) {
            $this->lines[$i]['quantity'] = Quantity::format(number_format($last['quantity'] + $scan['quantity'], 4, '.', ''));
            $this->recalcLine($i);

            return;
        }

        if ($i === null || ! empty($last['item_id']) || ! empty($last['account_id'])
            || filled($last['description'] ?? null) || (float) ($last['unit_price'] ?? 0) !== 0.0) {
            $this->addLine();
            $i = array_key_last($this->lines);
        }
        $this->lines[$i]['item_id'] = $scan['item_id'];
        $this->lines[$i]['quantity'] = Quantity::format($scan['quantity']);
        $this->updatedLines($scan['item_id'], "$i.item_id");
    }
}
