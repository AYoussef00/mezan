<?php

namespace App\Services\Inventory;

use App\Models\Item;
use App\Models\ItemBarcode;

final class BarcodeResolver
{
    /** @return array{item_id:int, quantity:string, unit:string, name:string}|null */
    public static function resolve(int $companyId, string $code): ?array
    {
        $code = rtrim($code, "\r\n");
        if ($code === '') {
            return null;
        }

        // Some databases compare strings case-insensitively. Confirm exact bytes,
        // and never let a retired barcode fall through to a different item's SKU.
        $barcode = ItemBarcode::where('company_id', $companyId)->where('code', $code)
            ->with(['item', 'unit'])->first();
        if ($barcode && $barcode->code === $code) {
            $item = $barcode->item;
            $unit = $barcode->unit;
            if (! $barcode->is_active || ! $item?->is_active || $item->company_id !== $companyId
                || ! $unit || $unit->company_id !== $companyId || $unit->item_id !== $item->id) {
                return null;
            }

            return ['item_id' => $item->id, 'quantity' => $unit->factor, 'unit' => $unit->name, 'name' => $item->name];
        }

        $matches = Item::where('company_id', $companyId)->where('is_active', true)
            ->where('sku', $code)->get()->whereStrict('sku', $code);
        if ($matches->count() !== 1) {
            return null;
        }

        $item = $matches->first();

        return ['item_id' => $item->id, 'quantity' => '1.0000', 'unit' => $item->baseUnitName(), 'name' => $item->name];
    }
}
