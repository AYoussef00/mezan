<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Documents authorize operators. The engine enforces tenant, site and carrying-value invariants. */
abstract class WarehouseCostingService implements InventoryCostingService
{
    abstract protected function received(StockMovement $movement): void;

    /** @return array{int, ?array} Positive cents and, where applicable, the FIFO slices. */
    abstract protected function consume(StockBalance $balance, string $qty): array;

    abstract protected function undo(StockMovement $movement): void;

    private function position(Item $item, MovementContext $ctx, string $ability): StockBalance
    {
        $id = $ctx->warehouseId ?? WarehouseAccess::resolve($item->company_id, null, $ability)->id;

        return WarehouseStock::lock($item, $id);
    }

    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx): StockMovement
    {
        $qty = WarehouseStock::positive($qty);
        $cents = $ctx->totalCostCents ?? WarehouseStock::portion($unitCostCents, $qty);
        if ($unitCostCents < 0 || $cents < 0) {
            throw new RuntimeException('Receipt cost must not be negative.');
        }

        return DB::transaction(function () use ($item, $ctx, $qty, $unitCostCents, $cents) {
            $balance = $this->position($item, $ctx, 'receive');
            $movement = $this->post($item, $balance, $ctx, $qty, $unitCostCents, $cents);
            $this->received($movement);

            return $movement;
        });
    }

    public function recordIssue(Item $item, string $qty, MovementContext $ctx): array
    {
        $qty = WarehouseStock::positive($qty);

        return DB::transaction(function () use ($item, $ctx, $qty) {
            $balance = $this->position($item, $ctx, 'issue');
            if (bccomp($qty, $balance->available(), 4) > 0) {
                throw InsufficientStockException::for($item, $qty, $balance->available());
            }
            [$cents, $layers] = $this->consume($balance, $qty);
            $unit = WarehouseStock::portion($cents, '1', $qty);
            $movement = $this->post($item, $balance, $ctx, '-'.$qty, $unit, -$cents, $layers);

            return ['movement' => $movement, 'cost_cents' => $cents];
        });
    }

    public function reverse(StockMovement $movement, ?MovementContext $ctx = null): StockMovement
    {
        return DB::transaction(function () use ($movement, $ctx) {
            $item = Item::where('company_id', $movement->company_id)->findOrFail($movement->item_id);
            $balance = WarehouseStock::lock($item, $movement->warehouse_id);
            $original = StockMovement::where('company_id', $item->company_id)->where('item_id', $item->id)
                ->where('warehouse_id', $balance->warehouse_id)->lockForUpdate()->findOrFail($movement->id);
            if ($original->reversal_of_movement_id || ($ctx?->warehouseId && $ctx->warehouseId !== $balance->warehouse_id)
                || StockMovement::where('reversal_of_movement_id', $original->id)->lockForUpdate()->first()) {
                throw new RuntimeException('This movement cannot be reversed.');
            }
            $this->undo($original);
            $context = MovementContext::for(
                $ctx?->movementDate ?? $original->movement_date,
                $ctx?->sourceType ?? $original->source_type,
                $ctx?->sourceId ?? $original->source_id,
                $ctx?->sourceLineId ?? $original->source_line_id,
                $ctx?->journalEntryId ?? $original->journal_entry_id,
                $ctx?->notes ?? "Reversal of movement {$original->id}",
                $balance->warehouse_id,
            );

            return $this->post($item, $balance, $context, bcsub('0', $original->qty_change, 4),
                $original->unit_cost_cents, -$original->total_cost_cents, reversalId: $original->id);
        });
    }

    private function post(
        Item $item, StockBalance $balance, MovementContext $ctx, string $change, int $unit, int $cents,
        ?array $layers = null, ?int $reversalId = null,
    ): StockMovement {
        $movement = StockMovement::create([
            'company_id' => $item->company_id, 'warehouse_id' => $balance->warehouse_id, 'item_id' => $item->id,
            'movement_date' => $ctx->movementDate->toDateString(), 'qty_change' => $change,
            'unit_cost_cents' => $unit, 'total_cost_cents' => $cents, 'consumed_layers' => $layers,
            'source_type' => $ctx->sourceType, 'source_id' => $ctx->sourceId, 'source_line_id' => $ctx->sourceLineId,
            'journal_entry_id' => $ctx->journalEntryId, 'reversal_of_movement_id' => $reversalId, 'notes' => $ctx->notes,
        ]);
        WarehouseStock::apply($item, $balance, $change, $cents);

        return $movement;
    }

    public function projectedOnHandAfterIssues(Item $item, string $totalIssueQty, ?int $warehouseId = null): string
    {
        $site = WarehouseAccess::resolve($item->company_id, $warehouseId, 'issue');
        $balance = StockBalance::where('company_id', $item->company_id)->where('warehouse_id', $site->id)
            ->where('item_id', $item->id)->first();

        return bcsub($balance?->available() ?? '0', $totalIssueQty, 4);
    }
}
