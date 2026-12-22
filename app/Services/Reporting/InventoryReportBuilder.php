<?php

namespace App\Services\Reporting;

use App\Enums\AccountSubtype;
use App\Enums\CostingMethod;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockMovement;
use App\Services\Inventory\StockTransit;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Warehouse-scoped read model. Quantities are in base units, values in signed home-currency cents. */
class InventoryReportBuilder
{
    /**
     * Backwards-compatible InventoryStatusTool entry point. Rows are per item/site;
     * unit_cost_cents stays an integer for money(int). A zero with can_cost=false
     * is a redaction, not a quotation. Consumers should omit costs in that case.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function stockStatus(Company $company, ?int $warehouseId = null, ?string $asOf = null, string $search = '', bool $lowOnly = false, ?float $threshold = null): Collection
    {
        $scope = InventoryReportScope::for($company, $warehouseId);

        return $this->stockQuery($scope, $asOf, $search, $lowOnly, $threshold)->get()
            ->map(fn ($row) => $this->row($scope, $row, $asOf));
    }

    /**
     * The dashboard and report pages page in SQL. A null perPage requests the
     * complete filtered result for CSV or a programmatic valuation.
     */
    public function snapshot(
        Company $company, ?int $warehouseId = null, ?string $asOf = null, string $search = '',
        bool $lowOnly = false, ?float $threshold = null, ?int $perPage = 25, bool $valuation = false,
    ): array {
        $scope = InventoryReportScope::for($company, $warehouseId);
        $query = $this->stockQuery($scope, $asOf, $search, $lowOnly, $threshold);
        $summary = (clone $query)->reorder()->selectRaw('COUNT(*) as row_count, COUNT(DISTINCT item_id) as item_count,
            SUM(CASE WHEN available <= reorder_point THEN 1 ELSE 0 END) as low_count,
            SUM(reserved) as reserved, SUM(value_cents) as physical_cents')->first();
        $rows = $perPage === null
            ? $query->get()->map(fn ($row) => $this->row($scope, $row, $asOf))
            : $query->paginate($perPage, total: (int) $summary->row_count)
                ->through(fn ($row) => $this->row($scope, $row, $asOf));

        // A low-stock filter describes physical positions, not shipments.
        $transit = $lowOnly ? collect() : $this->transit($scope, $asOf, $search);
        $physical = $scope->canCost() ? (int) $summary->physical_cents : null;
        $shipping = $scope->canCost() && ! $transit->containsStrict('value_cents', null)
            ? (int) $transit->sum('value_cents') : null;
        $total = $physical !== null && $shipping !== null ? $physical + $shipping : null;
        $ledger = $valuation && $scope->canReconcile && trim($search) === '' && ! $lowOnly
            ? $this->ledger($company, $asOf) : null;

        return [
            'warehouses' => $scope->warehouses, 'can_cost' => $scope->canCost(),
            'rows' => $rows, 'item_count' => (int) $summary->item_count, 'low_count' => (int) $summary->low_count,
            'reserved' => $asOf === null ? (float) $summary->reserved : null,
            'transit' => $transit, 'transit_qty' => round($transit->sum('qty'), 4),
            'physical_value_cents' => $physical, 'transit_value_cents' => $shipping, 'total_value_cents' => $total,
            'ledger_cents' => $ledger, 'difference_cents' => $ledger !== null && $total !== null ? $ledger - $total : null,
        ];
    }

    /** Current balances or end-of-day movements plus unsettled shipment portions, never both for the same units. */
    public function valuationSummary(Company $company, ?int $warehouseId = null, ?string $asOf = null, string $search = ''): array
    {
        return $this->snapshot($company, $warehouseId, $asOf, $search, perPage: null, valuation: true);
    }

    public function history(Company $company, Item $item, ?int $warehouseId = null, ?string $from = null, ?string $asOf = null, string $direction = ''): array
    {
        if ((int) $item->company_id !== $company->id) {
            throw new AuthorizationException;
        }
        $scope = InventoryReportScope::for($company, $warehouseId);
        $positions = $this->stockQuery($scope, $asOf, itemId: $item->id)->get()
            ->map(fn ($row) => $this->row($scope, $row, $asOf));
        $movements = StockMovement::query()->where('company_id', $company->id)->where('item_id', $item->id)
            ->where(fn ($q) => $q->whereIn('warehouse_id', $scope->ids())->when($scope->singleSite, fn ($q) => $q->orWhereNull('warehouse_id')))
            ->when($from !== null, fn ($q) => $q->where('movement_date', '>=', $this->date($from)->toDateString()))
            ->when($asOf !== null, fn ($q) => $q->where('movement_date', '<', $this->date($asOf)->addDay()->toDateString()))
            ->when($direction === 'in', fn ($q) => $q->where('qty_change', '>', 0))
            ->when($direction === 'out', fn ($q) => $q->where('qty_change', '<', 0))
            ->when($direction === 'reversal', fn ($q) => $q->whereNotNull('reversal_of_movement_id'))
            ->select(['id', 'warehouse_id', 'movement_date', 'source_type', 'source_id', 'qty_change', 'reversal_of_movement_id'])
            ->when($scope->canCost(), fn ($q) => $q->addSelect(['unit_cost_cents', 'total_cost_cents', 'notes']))
            ->orderByDesc('movement_date')->orderByDesc('id')->paginate(50);

        return [
            'movements' => $movements, 'warehouses' => $scope->warehouses, 'can_cost' => $scope->canCost(),
            'positions' => $positions, 'transit' => $this->transit($scope, $asOf, itemId: $item->id),
        ];
    }

    /** Only return positions in the selected scope. No item × warehouse Cartesian product. */
    private function stockQuery(
        InventoryReportScope $scope, ?string $asOf, string $search = '', bool $lowOnly = false,
        ?float $threshold = null, ?int $itemId = null,
    ): Builder {
        $company = $scope->company;
        $ids = $scope->ids();
        $items = DB::table('items as i')->where('i.company_id', $company->id)
            ->when(! $ids, fn ($q) => $q->whereRaw('1 = 0'))
            ->when($itemId !== null, fn ($q) => $q->where('i.id', $itemId))
            ->when(trim($search) !== '', fn ($q) => $this->search($q, $search))
            ->select(['i.id as item_id', 'i.name', 'i.sku']);
        $balances = DB::table('stock_balances')->where('company_id', $company->id)->whereIn('warehouse_id', $ids)
            ->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId));
        $site = count($ids) === 1 ? (int) $ids[0] : 'NULL';

        if ($asOf !== null) {
            // Issues and reversals already carry signed, exact cents. Today's
            // remaining FIFO layers and live reservations cannot describe the past.
            $history = DB::table('stock_movements')->where('company_id', $company->id)
                ->where('movement_date', '<', $this->date($asOf)->addDay()->toDateString())
                ->where(fn ($q) => $q->whereIn('warehouse_id', $ids)->when($scope->singleSite, fn ($q) => $q->orWhereNull('warehouse_id')))
                ->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId))
                ->selectRaw("item_id, COALESCE(warehouse_id, $site) as warehouse_id, SUM(qty_change) as qty, SUM(total_cost_cents) as cents")
                ->groupBy('item_id')->groupByRaw("COALESCE(warehouse_id, $site)");
            $items->leftJoinSub($history, 'h', 'h.item_id', '=', 'i.id')
                ->where(fn ($q) => $q->whereNotNull('h.item_id')->orWhere(fn ($q) => $q->whereNull('i.deleted_at')->where('i.track_inventory', true)))
                ->leftJoinSub($balances, 'b', fn ($join) => $join->on('b.item_id', '=', 'i.id')
                    ->whereRaw("b.warehouse_id = COALESCE(h.warehouse_id, $site)"))
                ->selectRaw("COALESCE(h.warehouse_id, $site) as warehouse_id, COALESCE(h.qty, 0) as qty, 0 as reserved");
            $value = 'COALESCE(h.cents, 0)';
        } else {
            $items->whereNull('i.deleted_at')->where('i.track_inventory', true)
                ->leftJoinSub($balances, 'b', 'b.item_id', '=', 'i.id')
                ->selectRaw("COALESCE(b.warehouse_id, $site) as warehouse_id, COALESCE(b.reserved, 0) as reserved");
            $qty = $value = '0';
            if ($scope->singleSite) {
                // The old item cache is company-wide: never consult it in multi-site companies.
                $qty = 'i.qty_on_hand_cached';
                $value = 'ROUND(i.qty_on_hand_cached * i.unit_cost_cents_cached)';
                if ($company->costing_method === CostingMethod::Fifo) {
                    $layers = DB::table('stock_layers')->where('company_id', $company->id)
                        ->where(fn ($q) => $q->whereIn('warehouse_id', $ids)->orWhereNull('warehouse_id'))
                        ->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId))
                        ->groupBy('item_id')->selectRaw('item_id, SUM(qty_remaining) as qty,
                            ROUND(SUM(COALESCE(value_remaining_cents, qty_remaining * unit_cost_cents))) as cents');
                    $items->leftJoinSub($layers, 'l', 'l.item_id', '=', 'i.id');
                    $qty = "COALESCE(l.qty, $qty)";
                    $value = "COALESCE(l.cents, $value)";
                }
            }
            $items->selectRaw("COALESCE(b.on_hand, $qty, 0) as qty");
            $value = "COALESCE(b.value_cents, $value, 0)";
        }

        $items->selectRaw(($scope->canCost() ? $value : 'NULL').' as value_cents')
            ->selectRaw('COALESCE(b.reorder_point, i.reorder_point) as configured_point');
        $positions = DB::query()->fromSub($items, 'positions')->select('positions.*')
            ->selectRaw('ROUND(qty - reserved, 4) as available')
            ->selectRaw($threshold === null ? 'configured_point as reorder_point' : 'CAST(? AS DECIMAL(18,4)) as reorder_point',
                $threshold === null ? [] : [$threshold]);

        return DB::query()->fromSub($positions, 'stock')
            ->when($lowOnly, fn ($q) => $q->whereColumn('available', '<=', 'reorder_point'))
            ->orderBy('name')->orderBy('item_id')->orderBy('warehouse_id');
    }

    private function row(InventoryReportScope $scope, object $row, ?string $asOf): array
    {
        $qty = round((float) $row->qty, 4);
        $value = $row->value_cents === null ? null : (int) $row->value_cents;
        $cost = $value !== null && $qty != 0 ? (int) round($value / $qty) : 0;
        $point = $row->reorder_point === null ? null : (float) $row->reorder_point;

        return [
            'item_id' => (int) $row->item_id, 'name' => $row->name, 'sku' => $row->sku,
            'warehouse_id' => $row->warehouse_id, 'warehouse' => $scope->warehouses->get($row->warehouse_id)?->name,
            'qty_on_hand' => $qty, 'qty' => $qty, 'reserved' => $asOf === null ? (float) $row->reserved : null,
            'available' => (float) $row->available, 'reorder_point' => $point,
            'below_reorder' => $point !== null && (float) $row->available <= $point,
            'can_cost' => $value !== null, 'unit_cost_cents' => $cost,
            'avg_cost_cents' => $value === null ? null : $cost, 'value_cents' => $value,
        ];
    }

    private function transit(InventoryReportScope $scope, ?string $asOf, string $search = '', ?int $itemId = null): Collection
    {
        $visible = $scope->warehouses->keys()->all();
        if (count($visible) < 2) {
            return collect();
        }
        $query = StockTransit::query($scope->company->id, $asOf)
            ->whereIn('from_warehouse_id', $visible)->whereIn('to_warehouse_id', $visible)
            ->when($scope->warehouseId !== null, fn ($q) => $q->where(fn ($q) => $q->where('from_warehouse_id', $scope->warehouseId)
                ->orWhere('to_warehouse_id', $scope->warehouseId)))
            ->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId));
        $columns = ['item_id', 'shipment_id', 'transfer_no', 'shipped_on', 'from_warehouse_id', 'to_warehouse_id', 'i.name', 'i.sku'];

        return DB::query()->fromSub($query, 't')->join('items as i', 'i.id', '=', 't.item_id')
            ->where('i.company_id', $scope->company->id)
            ->when(trim($search) !== '', fn ($q) => $this->search($q, $search))
            ->select($columns)->groupBy($columns)->selectRaw('SUM(remaining_qty) as qty')
            ->when($scope->canCost(), fn ($q) => $q->selectRaw('SUM(remaining_cents) as cents'))
            ->orderBy('shipped_on')->orderBy('shipment_id')->orderBy('item_id')->get()
            ->map(function ($row) use ($scope) {
                $cost = isset($row->cents) && in_array($row->from_warehouse_id, $scope->costIds)
                    && in_array($row->to_warehouse_id, $scope->costIds);

                return [
                    'item_id' => $row->item_id, 'sku' => $row->sku, 'name' => $row->name,
                    'transfer_no' => $row->transfer_no, 'shipment_id' => $row->shipment_id, 'shipped_on' => $row->shipped_on,
                    'from' => $scope->warehouses[$row->from_warehouse_id]->name, 'to' => $scope->warehouses[$row->to_warehouse_id]->name,
                    'qty' => round((float) $row->qty, 4), 'value_cents' => $cost ? (int) $row->cents : null,
                ];
            });
    }

    /** Posted debit less credit, including the transit account and custom item asset accounts. */
    private function ledger(Company $company, ?string $asOf): int
    {
        return (int) DB::table('journal_lines as j')->join('accounts as a', 'a.id', '=', 'j.account_id')
            ->join('journal_entries as e', 'e.id', '=', 'j.journal_entry_id')
            ->where('a.company_id', $company->id)->where('e.company_id', $company->id)->where('j.is_posted', true)
            ->when($asOf !== null, fn ($q) => $q->where('j.entry_date', '<=', $asOf))
            ->where(fn ($q) => $q->where('a.subtype', AccountSubtype::Inventory->value)
                ->orWhere('a.id', $company->default_inventory_asset_account_id)
                ->orWhereIn('a.id', DB::table('items')->where('company_id', $company->id)->select('inventory_asset_account_id')))
            ->sum(DB::raw('j.debit_cents - j.credit_cents'));
    }

    private function search(Builder $query, string $search): Builder
    {
        $term = '%'.addcslashes(trim($search), '%_\\').'%';

        return $query->where(fn ($q) => $q->where('i.name', 'like', $term)->orWhere('i.sku', 'like', $term)
            ->orWhereExists(fn ($codes) => $codes->selectRaw('1')->from('item_barcodes as code')
                ->whereColumn('code.company_id', 'i.company_id')->whereColumn('code.item_id', 'i.id')
                ->where('code.is_active', true)->where('code.code', trim($search))));
    }

    private function date(string $date): CarbonImmutable
    {
        if (! CarbonImmutable::hasFormat($date, 'Y-m-d') || CarbonImmutable::parse($date)->toDateString() !== $date) {
            throw ValidationException::withMessages(['asOf' => __('inventory_reports.invalid_date')]);
        }

        return CarbonImmutable::parse($date);
    }
}
