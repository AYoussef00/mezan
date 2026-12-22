<?php

namespace App\Services\Inventory;

use App\Models\StockBalance;
use App\Models\StockLayer;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

final class FifoCostingService extends WarehouseCostingService
{
    protected function received(StockMovement $movement): void
    {
        StockLayer::create([
            'company_id' => $movement->company_id, 'warehouse_id' => $movement->warehouse_id,
            'item_id' => $movement->item_id, 'stock_movement_id' => $movement->id,
            'qty_remaining' => $movement->qty_change, 'unit_cost_cents' => $movement->unit_cost_cents,
            'value_remaining_cents' => $movement->total_cost_cents,
        ]);
    }

    private function layers(StockBalance|StockMovement $position): Builder
    {
        return StockLayer::where('company_id', $position->company_id)
            ->where('warehouse_id', $position->warehouse_id)->where('item_id', $position->item_id)
            ->lockForUpdate();
    }

    protected function consume(StockBalance $balance, string $qty): array
    {
        $layers = $this->layers($balance)->where('qty_remaining', '>', 0)->lazyById(100);
        $portions = [];
        $cost = 0;
        foreach ($layers as $layer) {
            $take = bccomp($qty, $layer->qty_remaining, 4) > 0 ? $layer->qty_remaining : $qty;
            $slice = WarehouseStock::portion($layer->value_remaining_cents, $take, $layer->qty_remaining);
            $portions[] = [
                'layer_id' => $layer->id, 'qty' => $take,
                'unit_cost_cents' => $layer->unit_cost_cents, 'cost_cents' => $slice,
            ];
            $layer->qty_remaining = bcsub($layer->qty_remaining, $take, 4);
            $layer->value_remaining_cents -= $slice;
            $layer->save();
            $cost += $slice;
            $qty = bcsub($qty, $take, 4);
            if (bccomp($qty, '0', 4) === 0) {
                return [$cost, $portions];
            }
        }

        throw new RuntimeException('FIFO layers do not cover the warehouse balance.');
    }

    protected function undo(StockMovement $movement): void
    {
        if (bccomp($movement->qty_change, '0', 4) > 0) {
            $layer = $this->layers($movement)->where('stock_movement_id', $movement->id)->firstOrFail();
            if (bccomp($movement->qty_change, $layer->qty_remaining, 4) !== 0
                || $layer->value_remaining_cents !== $movement->total_cost_cents) {
                throw new RuntimeException('FIFO layer has been partially consumed. Reverse dependent issues first.');
            }
            $layer->delete();

            return;
        }

        $restored = '0';
        $value = 0;
        foreach ($movement->consumed_layers ?? [] as $row) {
            $layer = $this->layers($movement)->findOrFail($row['layer_id']);
            $layer->qty_remaining = bcadd($layer->qty_remaining, $row['qty'], 4);
            $layer->value_remaining_cents += $row['cost_cents'];
            $layer->save();
            $restored = bcadd($restored, $row['qty'], 4);
            $value += $row['cost_cents'];
        }
        if (bccomp($restored, bcsub('0', $movement->qty_change, 4), 4) !== 0 || $value !== -$movement->total_cost_cents) {
            throw new RuntimeException('Incomplete FIFO reversal allocation.');
        }
    }
}
