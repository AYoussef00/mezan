<?php

namespace App\Actions\Sales;

use App\Models\Item;
use App\Services\Inventory\WarehouseAccess;

final class SalesLineWarehouse
{
    /** Resolve the default only for inventory. A service sale needs no warehouse permissions. */
    public static function resolve(int $companyId, array $line, string $ability = 'issue'): ?int
    {
        $warehouseId = $line['warehouse_id'] ?? null;
        if (! $warehouseId && (empty($line['item_id']) || ! Item::query()
            ->where('company_id', $companyId)->whereKey($line['item_id'])->where('track_inventory', true)->exists())) {
            return null;
        }

        return WarehouseAccess::resolve($companyId, $warehouseId ?: null, $ability)->id;
    }
}
