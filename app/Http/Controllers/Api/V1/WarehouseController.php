<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Concerns\AppliesApiListFilters;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLookup;
use App\Services\Inventory\StockTransferAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

final class WarehouseController extends ApiController
{
    use AppliesApiListFilters;

    public function index(Request $request): AnonymousResourceCollection
    {
        $company = $this->company();
        $lookup = InventoryLookup::forMember($company, StockTransferAccess::actor($company));
        $query = Warehouse::query()->where('company_id', $company->id)->whereKey($lookup->warehouses->keys())
            ->select(['id', 'code', 'name', 'kind', 'location_id']);
        $this->applyApiListFilters($query, $request, [
            'status_column' => false,
            'search' => ['code', 'name'],
            'sortable' => ['id', 'code', 'name'],
            'default_sort' => ['code', 'asc'],
        ]);

        return JsonResource::collection($this->paginateApi($query->orderBy('id'), $request)
            ->through(fn (Warehouse $site) => [
                ...$site->only(['id', 'code', 'name', 'kind', 'location_id']),
                'is_default' => $site->id === $company->default_warehouse_id,
                'can_cost' => $lookup->canSeeCost($site->id),
            ]));
    }
}
