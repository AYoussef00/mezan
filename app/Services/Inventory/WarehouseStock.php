<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** Only call from an authorized document workflow, inside its posting transaction. */
final class WarehouseStock
{
    public static function lock(Item $item, int $warehouseId): StockBalance
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Inventory writes require a transaction.');
        }

        // Always lock the parent first, including when the site has no balance row yet.
        $locked = Item::query()->where('company_id', $item->company_id)
            ->where('track_inventory', true)->lockForUpdate()->findOrFail($item->id);
        Warehouse::query()->where('company_id', $locked->company_id)->where('is_active', true)
            ->where('kind', 'physical')->sharedLock()->findOrFail($warehouseId);
        $keys = ['company_id' => $locked->company_id, 'item_id' => $locked->id, 'warehouse_id' => $warehouseId];
        $balance = StockBalance::query()->where($keys)->lockForUpdate()->first();

        return $balance ?? StockBalance::create($keys + [
            'on_hand' => '0', 'reserved' => '0', 'value_cents' => 0, 'version' => 0,
        ]);
    }

    public static function positive(string $qty): string
    {
        if (! preg_match('/^\d+(?:\.\d{1,4})?$/D', $qty) || bccomp($qty, '0', 4) <= 0) {
            throw new RuntimeException('Expected a positive quantity with at most four decimal places.');
        }

        return bcadd($qty, '0', 4);
    }

    public static function reserve(Item $item, int $warehouseId, string $qty): void
    {
        $qty = self::positive($qty);
        $balance = self::lock($item, $warehouseId);
        if (bccomp($balance->available(), $qty, 4) < 0) {
            throw InsufficientStockException::for($item, $qty, $balance->available());
        }
        $balance->reserved = bcadd($balance->reserved, $qty, 4);
        $balance->version++;
        $balance->save();
    }

    public static function release(Item $item, int $warehouseId, string $qty): void
    {
        $qty = self::positive($qty);
        $balance = self::lock($item, $warehouseId);
        if (bccomp($balance->reserved, $qty, 4) < 0) {
            throw new RuntimeException('Cannot release more units than were reserved.');
        }
        $balance->reserved = bcsub($balance->reserved, $qty, 4);
        $balance->version++;
        $balance->save();
    }

    /** Round once, at the boundary where a portion becomes a posted amount. */
    public static function portion(int $cents, string $qty, string $whole = '1'): int
    {
        $amount = bcdiv(bcmul((string) $cents, $qty, 4), $whole, 1);
        $rounded = bcadd($amount, '0.5', 0);
        if ($cents < 0 || bccomp($rounded, (string) PHP_INT_MAX, 0) > 0) {
            throw new RuntimeException('Invalid stock value.');
        }

        return (int) $rounded;
    }

    public static function apply(Item $item, StockBalance $balance, string $change, int $cents): void
    {
        $balance->on_hand = bcadd($balance->on_hand, $change, 4);
        $balance->value_cents += $cents;
        if (bccomp($balance->available(), '0', 4) < 0 || $balance->value_cents < 0
            || (bccomp($balance->on_hand, '0', 4) === 0 && $balance->value_cents !== 0)) {
            throw new RuntimeException('This movement would leave inconsistent stock. Check subsequent issues and reservations.');
        }
        $balance->version++;
        $balance->save();

        // Legacy consumers show all physical stock. Never use this cache for issuing.
        $qty = '0';
        $value = 0;
        $positions = StockBalance::query()->where('company_id', $item->company_id)
            ->where('item_id', $item->id)->orderBy('warehouse_id')->lockForUpdate()->get();
        foreach ($positions as $position) {
            $qty = bcadd($qty, $position->on_hand, 4);
            $value += $position->value_cents;
        }
        $item->refresh()->forceFill([
            'qty_on_hand_cached' => $qty,
            'unit_cost_cents_cached' => bccomp($qty, '0', 4) > 0 ? self::portion($value, '1', $qty) : 0,
        ])->save();
    }
}
