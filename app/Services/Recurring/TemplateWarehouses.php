<?php

namespace App\Services\Recurring;

use App\Models\Item;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class TemplateWarehouses
{
    /**
     * Resolve once per distinct site, not once per line. Only WarehouseAccess
     * can decide whether a missing selection is unambiguous company-wide.
     *
     * @return array<int, int> Warehouse IDs keyed by inventory line index.
     */
    public static function resolve(int $companyId, iterable $lines, string $ability): array
    {
        $lines = collect($lines)->values();
        $ids = $lines->pluck('item_id')->filter()->unique();
        if ($ids->isEmpty()) {
            return [];
        }

        $items = Item::query()->where('company_id', $companyId)->whereIn('id', $ids)
            ->pluck('track_inventory', 'id');
        $resolved = $sites = [];
        foreach ($lines as $index => $line) {
            $itemId = $line['item_id'] ?? null;
            if (! $itemId) {
                continue;
            }
            if (! $items->has($itemId)) {
                throw ValidationException::withMessages(["lines.$index.item_id" => __('recurring_stock.invalid_item')]);
            }
            if (! $items->get($itemId)) {
                continue;
            }

            $id = $line['warehouse_id'] ?? null;
            if ($id === '') {
                $id = null;
            }
            try {
                $resolved[$index] = $sites[$id ?? 'default'] ??= WarehouseAccess::resolve($companyId, $id, $ability)->id;
            } catch (AuthorizationException|ValidationException) {
                throw ValidationException::withMessages(["lines.$index.warehouse_id" => __('recurring_stock.unavailable')]);
            }
        }

        return $resolved;
    }
}
