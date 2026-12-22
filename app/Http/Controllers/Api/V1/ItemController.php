<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\MasterData\SaveItem;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreItemRequest;
use App\Http\Requests\Api\V1\UpdateItemRequest;
use App\Http\Resources\Api\V1\ItemResource;
use App\Models\Item;
use App\Services\Inventory\ItemCatalogue;
use App\Services\Inventory\OpeningStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ItemController extends ApiController
{
    use AppliesApiListFilters;

    private function catalogue(?Request $request = null): Builder
    {
        $warehouseId = $request?->validate(['warehouse_id' => ['nullable', 'integer', 'min:1']])['warehouse_id'] ?? null;

        return ItemCatalogue::query($this->company(), $warehouseId, includeCost: true)->with(['units', 'barcodes.unit']);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->catalogue($request);
        if ($request->filled('search')) {
            $term = '%'.$request->string('search').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('sku', 'like', $term)
                ->orWhereHas('barcodes', fn ($codes) => $codes->where('code', 'like', $term)));
        }

        $this->applyApiListFilters($query, $request, [
            'status_column' => null,
            'sortable' => ['name', 'sku', 'default_price_cents', 'id'],
            'default_sort' => ['name', 'asc'],
        ]);

        return ItemResource::collection($this->paginateApi($query, $request));
    }

    public function show(Request $request, Item $item): ItemResource
    {
        return new ItemResource($this->catalogue($request)->findOrFail($item->id));
    }

    public function store(StoreItemRequest $request): JsonResponse
    {
        $item = $this->posting(fn (): Item => app(SaveItem::class)->handle($request->validated()));

        return (new ItemResource($this->catalogue()->findOrFail($item->id)))->response()->setStatusCode(201);
    }

    public function update(UpdateItemRequest $request, Item $item): ItemResource
    {
        $item = $this->posting(fn (): Item => app(SaveItem::class)->handle($request->validated(), $item));

        return new ItemResource($this->catalogue()->findOrFail($item->id));
    }

    public function destroy(Item $item): JsonResponse
    {
        DB::transaction(function () use ($item): void {
            $item = Item::lockForUpdate()->findOrFail($item->id);
            OpeningStock::assertEmpty($item);
            $item->delete();
        });

        return response()->json(null, 204);
    }
}
