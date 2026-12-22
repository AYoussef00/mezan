<?php

namespace App\Services\Inventory;

use App\Models\Company;
use App\Models\Item;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Never expose the company-wide stock cache to a site-restricted catalogue reader. */
final class ItemCatalogue
{
    /** @return Builder<Item> */
    public static function query(Company $company, ?int $warehouseId = null, bool $includeCost = false): Builder
    {
        $ids = StockAdjustmentAccess::warehouses($company)->pluck('id');
        if ($warehouseId !== null) {
            if (! $ids->containsStrict($warehouseId)) {
                throw new AuthorizationException(__('warehouses.denied'));
            }
            $ids = collect([$warehouseId]);
        }

        $items = Item::query()->select('items.*')->where('items.company_id', $company->id);
        if ($ids->isEmpty()) {
            return $items;
        }

        $balances = DB::table('stock_balances')->where('company_id', $company->id)
            ->whereColumn('stock_balances.item_id', 'items.id')->whereIn('warehouse_id', $ids);
        $items->selectSub((clone $balances)->selectRaw('COALESCE(SUM(on_hand), 0)'), 'visible_qty');
        if ($includeCost) {
            $items->selectSub((clone $balances)->selectRaw('COALESCE(SUM(reserved), 0)'), 'visible_reserved');
            if ($ids->diff(StockAdjustmentAccess::warehouses($company, 'cost')->pluck('id'))->isEmpty()) {
                $items->selectSub($balances->selectRaw('COALESCE(SUM(value_cents), 0)'), 'visible_value_cents');
            }
        }

        return $items;
    }
}
