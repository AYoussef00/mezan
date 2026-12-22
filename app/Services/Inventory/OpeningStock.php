<?php

namespace App\Services\Inventory;

use App\Models\Company;
use App\Models\Item;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OpeningStock
{
    public static function warehouse(Company $company, ?int $id = null, ?string $code = null): Warehouse
    {
        $sites = Warehouse::where('company_id', $company->id)->where('kind', 'physical')->where('is_active', true);
        if ($code !== null) {
            if ($code === 'MAIN') {
                WarehouseAccess::main($company->id);
            }
            $id = (clone $sites)->where('code', $code)->value('id');
            if ($id === null) {
                throw ValidationException::withMessages(['warehouse_code' => __('inventory_barcodes.invalid_warehouse')]);
            }
        }

        try {
            // Opening lines post immediately; match the poster's member/API-key policy.
            return $sites->findOrFail(StockAdjustmentAccess::resolve($company, $id, 'approve'));
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['opening_warehouse_id' => __('inventory_barcodes.invalid_warehouse')]);
        }
    }

    /** Called with the item locked: transfers can net to zero across sites. */
    public static function assertEmpty(Item $item): void
    {
        if ((float) $item->qty_on_hand_cached !== 0.0 || DB::table('stock_balances')
            ->where('company_id', $item->company_id)->where('item_id', $item->id)
            ->where(fn ($query) => $query->where('on_hand', '!=', 0)->orWhere('reserved', '!=', 0)->orWhere('value_cents', '!=', 0))
            ->lockForUpdate()->first() || DB::table('stock_shipment_lines')
            ->where('company_id', $item->company_id)->where('item_id', $item->id)
            ->where('remaining_qty', '>', 0)->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['track_inventory' => __('inventory_barcodes.live_stock')]);
        }
    }
}
