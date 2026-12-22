<?php

namespace App\Services\Inventory;

use App\Models\StockBalance;
use App\Models\StockMovement;
use RuntimeException;

final class WeightedAverageCostingService extends WarehouseCostingService
{
    protected function received(StockMovement $movement): void
    {
        // The warehouse's total carrying value is the pool. No separate layers.
    }

    protected function consume(StockBalance $balance, string $qty): array
    {
        return [WarehouseStock::portion($balance->value_cents, $qty, $balance->on_hand), null];
    }

    protected function undo(StockMovement $movement): void
    {
        if (bccomp($movement->qty_change, '0', 4) < 0) {
            return;
        }

        // Later issues used this pool's average. Never reprice already posted COGS.
        $dependent = StockMovement::where('company_id', $movement->company_id)
            ->where('warehouse_id', $movement->warehouse_id)->where('item_id', $movement->item_id)
            ->where('id', '>', $movement->id)->where('qty_change', '<', 0)
            ->whereNull('reversal_of_movement_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('stock_movements as reversed')
                ->whereColumn('reversed.reversal_of_movement_id', 'stock_movements.id'))
            ->lockForUpdate()->first();
        if ($dependent) {
            throw new RuntimeException('Reverse dependent warehouse issues before reversing this receipt.');
        }
    }
}
