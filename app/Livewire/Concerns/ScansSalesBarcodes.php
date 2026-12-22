<?php

namespace App\Livewire\Concerns;

use App\Services\Inventory\BarcodeResolver;
use App\Support\Quantity;

trait ScansSalesBarcodes
{
    public string $barcode = '';

    public function scanBarcode(): void
    {
        $this->resetErrorBag('barcode');
        $code = rtrim($this->barcode, "\r\n");
        $this->barcode = '';
        if ($code === '') {
            return;
        }

        $match = BarcodeResolver::resolve($this->company->id, $code);
        if (! $match) {
            $this->addError('barcode', __('sales_stock.unknown_barcode'));

            return;
        }

        $i = array_key_last($this->lines);
        $last = $this->lines[$i] ?? [];
        if ($i === null || ! empty($last['item_id']) || ! empty($last['sales_order_line_id'])
            || ($last['account_id'] ?? null) !== ($this->emptyLine()['account_id'] ?? null)
            || filled($last['description'] ?? null) || (float) ($last['unit_price'] ?? 0) !== 0.0) {
            $this->addLine();
            $i = array_key_last($this->lines);
        }

        $this->lines[$i]['item_id'] = $match['item_id'];
        $this->lines[$i]['quantity'] = Quantity::format(bcadd($match['quantity'], '0', 4));
        // Use the normal picker so pricing, taxes and bundle expansion stay identical.
        $this->updatedLines($match['item_id'], "{$i}.item_id");
    }
}
