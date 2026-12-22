<?php

namespace App\Livewire\Concerns;

use App\Models\Item;
use App\Models\StockBalance;
use App\Services\Inventory\WarehouseAccess;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

trait SelectsSalesWarehouse
{
    protected function warehouseAbility(): string
    {
        return 'issue';
    }

    #[Computed]
    public function stockItemIds(): Collection
    {
        $ids = collect($this->lines)->pluck('item_id')->filter(fn ($id) => is_numeric($id))->unique();

        return Item::query()->where('company_id', $this->company->id)
            ->whereIn('id', $ids)->where('track_inventory', true)->pluck('id');
    }

    #[Computed]
    public function salesWarehouses(): Collection
    {
        return WarehouseAccess::visible($this->company)
            ->filter(fn ($warehouse) => WarehouseAccess::can($this->company, $warehouse->id, $this->warehouseAbility()))
            ->keyBy('id');
    }

    #[Computed]
    public function defaultSalesWarehouseId(): ?int
    {
        if ($this->salesWarehouses->count() !== 1) {
            return null;
        }
        // A single visible site may be one of many: the access policy decides
        // whether an implicit warehouse is permitted.
        try {
            return WarehouseAccess::resolve($this->company->id, null, $this->warehouseAbility())->id;
        } catch (AuthorizationException|ValidationException) {
            return null;
        }
    }

    protected function lineWarehouseId(array $line): ?int
    {
        if (! $this->stockItemIds->contains($line['item_id'] ?? null)) {
            return null;
        }

        $id = ($line['warehouse_id'] ?? null) ?: $this->defaultSalesWarehouseId;
        if (! $id || ! $this->salesWarehouses->has($id)) {
            throw ValidationException::withMessages(['lines' => __('sales_stock.unavailable')]);
        }

        return $id;
    }

    #[Computed]
    public function warehouseAvailability(): array
    {
        $balances = StockBalance::query()->where('company_id', $this->company->id)
            ->whereIn('warehouse_id', $this->salesWarehouses->keys())
            ->whereIn('item_id', $this->stockItemIds)
            ->get(['warehouse_id', 'item_id', 'on_hand', 'reserved']);

        $available = [];
        foreach ($balances as $balance) {
            $available[$balance->warehouse_id][$balance->item_id] = Quantity::format(bcsub($balance->on_hand, $balance->reserved, 4));
        }

        return $available;
    }
}
