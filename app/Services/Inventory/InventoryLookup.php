<?php

namespace App\Services\Inventory;

use App\Enums\Section;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** One request's physical sites. A warehouse filter can narrow, never extend, this set. */
final class InventoryLookup
{
    private array $cost = [];

    /** @param Collection<int, Warehouse> $warehouses */
    private function __construct(
        private readonly Company $company,
        private readonly ?User $actor,
        public readonly Collection $warehouses,
    ) {}

    public static function forMember(Company $company, User $actor): self
    {
        if (! $company->usesInventory() || ! $company->sectionEnabled(Section::Inventory)
            || ! $actor->canAccessSection($company, Section::Inventory)) {
            throw new AuthorizationException;
        }

        return new self($company, $actor, WarehouseAccess::visible($company, $actor)->keyBy('id'));
    }

    public static function forMcp(Company $company): self
    {
        if (app()->bound('current_api_key')) {
            $actor = StockAdjustmentAccess::actor($company);
            if ($actor === null && $company->usesInventory() && $company->sectionEnabled(Section::Inventory)) {
                // Legacy company keys have no individual cost grants and are single-site only.
                $sites = StockAdjustmentAccess::warehouses($company);
                if ($sites->isNotEmpty()) {
                    return new self($company, null, $sites->keyBy('id'));
                }
            }
        } else {
            $actor = Auth::guard('api')->user();
        }

        return self::forMember($company, $actor ?? throw new AuthorizationException);
    }

    public function canSeeCost(int $warehouseId): bool
    {
        return $this->cost[$warehouseId] ??= $this->actor !== null && $this->warehouses->has($warehouseId)
            && WarehouseAccess::can($this->company, $warehouseId, 'cost', $this->actor);
    }

    /** @return Builder<Item> */
    public function balances(?int $warehouseId = null, string $search = ''): Builder
    {
        $ids = $this->warehouses->keys();
        if ($warehouseId !== null && ! $this->warehouses->has($warehouseId)) {
            throw new AuthorizationException(__('warehouses.denied'));
        }

        // Incoming stock is not on hand. Check both endpoints before aggregating,
        // even when the caller has selected just the destination.
        $incoming = StockTransit::query($this->company->id)
            ->whereIn('from_warehouse_id', $ids)->whereIn('to_warehouse_id', $ids)
            ->groupBy('item_id', 'to_warehouse_id')
            ->selectRaw('item_id, to_warehouse_id, SUM(remaining_qty) as incoming');

        // Only legacy single-site MCP keys can see a pre-ledger quantity, and
        // only for an item that has never had a balance at ANY site.
        $onHand = $this->actor === null
            ? 'CASE WHEN NOT EXISTS (SELECT 1 FROM stock_balances prior_balance WHERE prior_balance.company_id = items.company_id AND prior_balance.item_id = items.id) THEN items.qty_on_hand_cached ELSE b.on_hand END'
            : 'b.on_hand';

        // Include unstocked items (including a shipment's first arrival at a site).
        $query = Item::query()->where('items.company_id', $this->company->id)->where('items.track_inventory', true)
            ->crossJoin('warehouses as site')->where('site.company_id', $this->company->id)
            ->whereIn('site.id', $warehouseId === null ? $ids : [$warehouseId])
            ->leftJoin('stock_balances as b', fn (JoinClause $join) => $join
                ->on('b.company_id', 'items.company_id')->on('b.item_id', 'items.id')->on('b.warehouse_id', 'site.id'))
            ->leftJoinSub($incoming, 'shipments', fn (JoinClause $join) => $join
                ->on('shipments.item_id', 'items.id')->on('shipments.to_warehouse_id', 'site.id'))
            ->select(['items.id as item_id', 'items.name as name', 'items.sku as sku', 'site.id as warehouse_id',
                'site.code as warehouse_code', 'site.name as warehouse_name', 'b.value_cents', 'b.version'])
            ->selectRaw("COALESCE({$onHand}, 0) as on_hand, COALESCE(b.reserved, 0) as reserved")
            ->selectRaw('COALESCE(b.reorder_point, items.reorder_point) as reorder_point, COALESCE(shipments.incoming, 0) as in_transit')
            ->withCasts(['on_hand' => 'decimal:4', 'reserved' => 'decimal:4', 'in_transit' => 'decimal:4']);

        if ($search !== '') {
            $scan = BarcodeResolver::resolve($this->company->id, $search);
            if ($scan) {
                $query->where('items.id', $scan['item_id']);
            } else {
                $term = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn ($q) => $q->where('items.name', 'like', $term)->orWhere('items.sku', 'like', $term)
                    ->orWhere('site.code', 'like', $term)->orWhere('site.name', 'like', $term));
            }
        }

        return $query;
    }

    public function describe(Item $row, bool $includeCost = false): array
    {
        $available = bcsub($row->on_hand, $row->reserved, 4);

        return [
            ...$row->only(['warehouse_id', 'warehouse_code', 'warehouse_name', 'item_id', 'name', 'sku',
                'on_hand', 'reserved', 'in_transit', 'reorder_point']),
            'available' => $available,
            'below_reorder' => $row->reorder_point !== null && bccomp($available, $row->reorder_point, 4) <= 0,
            'version' => (int) $row->version,
            ...($includeCost && $this->canSeeCost($row->warehouse_id) ? ['value_cents' => (int) $row->value_cents] : []),
        ];
    }

    /** @return Collection<int, string> */
    public function onHandByItem(): Collection
    {
        return StockBalance::query()->where('company_id', $this->company->id)
            ->whereIn('warehouse_id', $this->warehouses->keys())->groupBy('item_id')
            ->selectRaw('item_id, SUM(on_hand) as on_hand')->pluck('on_hand', 'item_id');
    }
}
