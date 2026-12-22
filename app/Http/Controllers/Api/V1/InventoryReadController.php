<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\AppliesApiListFilters;
use App\Models\Item;
use App\Models\StockMovement;
use App\Services\Inventory\BarcodeResolver;
use App\Services\Inventory\InventoryLookup;
use App\Services\Inventory\StockTransferAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

final class InventoryReadController extends ApiController
{
    use AppliesApiListFilters;

    public function balances(Request $request): AnonymousResourceCollection
    {
        $lookup = $this->lookup($request);
        $request->validate(['search' => 'sometimes|string|max:120']);
        $query = $lookup->balances($request->integer('warehouse_id') ?: null, $request->string('search')->trim()->toString());
        if ($request->filled('item_id')) {
            $query->where('items.id', $request->integer('item_id'));
        }
        $this->applyApiListFilters($query, $request, [
            'status_column' => false,
            'sortable' => ['warehouse_id', 'item_id', 'name', 'sku', 'on_hand', 'reserved'],
            'default_sort' => ['warehouse_id', 'asc'],
        ]);

        return JsonResource::collection($this->paginateApi($query->orderBy('site.id')->orderBy('items.id'), $request)
            ->through(fn (Item $row) => $lookup->describe($row, includeCost: true)));
    }

    public function movements(Request $request): AnonymousResourceCollection
    {
        $lookup = $this->lookup($request);
        $request->validate(['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d']);
        $query = StockMovement::query()->where('company_id', $this->company()->id)
            ->whereIn('warehouse_id', $lookup->warehouses->keys());
        foreach (['warehouse_id', 'item_id'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->integer($field));
            }
        }
        $this->applyApiListFilters($query, $request, [
            'status_column' => false,
            'date_column' => 'movement_date',
            'sortable' => ['id', 'movement_date', 'item_id', 'warehouse_id', 'qty_change'],
            'default_sort' => ['movement_date', 'desc'],
        ]);

        // Do not serialize consumed layers, notes, journals or model relations.
        return JsonResource::collection($this->paginateApi($query->latest('id'), $request)
            ->through(fn (StockMovement $move) => [
                ...$move->only(['id', 'warehouse_id', 'item_id', 'qty_change', 'source_id', 'reversal_of_movement_id']),
                'source_type' => $move->source_type === null ? null : class_basename($move->source_type),
                'movement_date' => $move->movement_date->toDateString(),
                ...($lookup->canSeeCost($move->warehouse_id) ? $move->only(['unit_cost_cents', 'total_cost_cents']) : []),
            ]));
    }

    public function resolve(Request $request): JsonResource
    {
        $this->lookup($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:100']]);
        $scan = BarcodeResolver::resolve($this->company()->id, $data['code']);
        abort_if($scan === null, 404);

        return new JsonResource($scan);
    }

    private function lookup(Request $request): InventoryLookup
    {
        $company = $this->company();
        $lookup = InventoryLookup::forMember($company, StockTransferAccess::actor($company));
        $request->validate(['warehouse_id' => 'sometimes|integer|min:1', 'item_id' => 'sometimes|integer|min:1']);
        abort_if($lookup->warehouses->isEmpty() || ($request->filled('warehouse_id')
            && ! $lookup->warehouses->has($request->integer('warehouse_id'))), 403);

        return $lookup;
    }
}
