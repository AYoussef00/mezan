<?php

namespace App\Services\Restore;

use App\Services\Inventory\WarehouseAccess;
use App\Services\Restore\Exceptions\BundleValidationException;
use Illuminate\Support\Facades\DB;

/** Inventory cycles and single-site upgrades, inside the company restore transaction. */
final class InventoryRestore
{
    private readonly ?int $mainId;

    /** @var array<int, true>|null */
    private ?array $trackedItems = null;

    public function __construct(
        private readonly int $companyId,
        private readonly IdMapper $ids,
        bool $singleSite,
    ) {
        // The restore bypasses company observers. Only pre-warehouse bundles
        // need new system sites; current bundles contain their own site IDs.
        $this->mainId = $singleSite ? WarehouseAccess::main($companyId)->id : null;
    }

    /**
     * @param  array<string,mixed>  $payload  Already remapped to local IDs.
     * @return array<string,mixed>
     */
    public function stage(string $table, array $payload): array
    {
        if ($this->mainId === null || ! isset(RowTransformer::PARENT_FK_MAP[$table]['warehouse_id'])) {
            return $payload;
        }

        if (in_array($table, ['stock_adjustment_lines', 'stock_movements', 'stock_layers'], true)) {
            $payload['warehouse_id'] = $this->mainId;
        } elseif (isset($payload['item_id'])) {
            // Don't turn non-stock document lines into warehouse lines.
            $this->trackedItems ??= array_fill_keys(DB::table('items')->where('company_id', $this->companyId)
                ->where('track_inventory', true)->pluck('id')->all(), true);
            if (isset($this->trackedItems[$payload['item_id']])) {
                $payload['warehouse_id'] = $this->mainId;
            }
        }
        if ($table === 'stock_layers') {
            $payload['value_remaining_cents'] = self::value($payload['qty_remaining'], $payload['unit_cost_cents']);
        }

        return $payload;
    }

    public function finish(): void
    {
        // Layer IDs only exist after movements; movement IDs only exist after
        // transfer events. Walk just the JSON columns in bounded chunks, once.
        $movements = DB::table('stock_movements')->where('company_id', $this->companyId);
        foreach ((clone $movements)->whereNotNull('consumed_layers')->select('id', 'consumed_layers')->lazyById() as $movement) {
            $layers = json_decode($movement->consumed_layers, true, flags: JSON_THROW_ON_ERROR);
            foreach ($layers as $index => $part) {
                $oldId = $part['layer_id'] ?? null;
                // Legacy receipt voids hard-deleted a layer after reversing
                // all its issues. Preserve the historical costs, not a stale ID.
                if (! $this->ids->has('stock_layers', (int) $oldId)
                    && (clone $movements)->where('reversal_of_movement_id', $movement->id)->exists()) {
                    $layers[$index]['layer_id'] = null;
                } else {
                    $layers[$index]['layer_id'] = $this->ids->requireId('stock_layers', $oldId);
                }
            }
            (clone $movements)->where('id', $movement->id)->update([
                'consumed_layers' => json_encode($layers, JSON_THROW_ON_ERROR),
            ]);
        }

        $events = DB::table('stock_transfer_events')->where('company_id', $this->companyId);
        foreach ((clone $events)->select('id', 'details')->lazyById() as $event) {
            $details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);
            foreach ($details as $index => $line) {
                $details[$index]['item_id'] = $this->ids->requireId('items', $line['item_id'] ?? null);
                foreach ($line['movement_ids'] ?? [] as $key => $oldId) {
                    $details[$index]['movement_ids'][$key] = $this->ids->requireId('stock_movements', $oldId);
                }
            }
            (clone $events)->where('id', $event->id)->update([
                'details' => json_encode($details, JSON_THROW_ON_ERROR),
            ]);
        }

        if ($this->mainId !== null) {
            $this->restoreSingleSiteBalances();
        }
    }

    private function restoreSingleSiteBalances(): void
    {
        if (DB::table('stock_balances')->where('company_id', $this->companyId)->exists()) {
            throw new BundleValidationException('Stock balances are missing their warehouse table.');
        }

        $layers = DB::table('stock_layers')->where('company_id', $this->companyId)
            ->selectRaw('item_id, SUM(value_remaining_cents) as layer_value')->groupBy('item_id');
        $items = DB::table('items')->where('items.company_id', $this->companyId)
            ->where('items.track_inventory', true)
            ->leftJoinSub($layers, 'layers', 'layers.item_id', '=', 'items.id')
            ->select('items.id', 'qty_on_hand_cached', 'unit_cost_cents_cached', 'reorder_point', 'layer_value');

        foreach ($items->lazyById(column: 'items.id', alias: 'id') as $item) {
            DB::table('stock_balances')->insert([
                'company_id' => $this->companyId, 'warehouse_id' => $this->mainId, 'item_id' => $item->id,
                'on_hand' => $item->qty_on_hand_cached, 'reserved' => 0,
                'value_cents' => $item->layer_value ?? self::value($item->qty_on_hand_cached, $item->unit_cost_cents_cached),
                'reorder_point' => $item->reorder_point, 'version' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private static function value(string $qty, int $unitCost): int
    {
        return (int) bcround(bcmul($qty, (string) $unitCost, 4));
    }
}
