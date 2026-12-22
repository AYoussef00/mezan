<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Inventory\StockCountWorkflow;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Resources\Api\V1\StockCountResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StockCountController extends ApiController
{
    use AppliesApiListFilters;

    public function __construct(private StockCountWorkflow $counts) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->counts->visible();
        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->integer('warehouse_id'));
        }
        $this->applyApiListFilters($query, $request, [
            'date_column' => 'created_at',
            'sortable' => ['id', 'created_at', 'submitted_at', 'approved_at'],
        ]);

        return StockCountResource::collection($this->paginateApi($query, $request));
    }

    public function show(int $stockCount): StockCountResource
    {
        return new StockCountResource($this->counts->visible()->with('lines')->findOrFail($stockCount));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'item_ids' => ['required', 'array'],
        ]);
        $count = $this->counts->start($data['warehouse_id'], $data['item_ids']);

        return (new StockCountResource($count))->response()->setStatusCode(201);
    }

    public function update(Request $request, int $stockCount): StockCountResource
    {
        $request->validate(['lines' => ['required', 'array']]);

        return new StockCountResource($this->counts->record($stockCount, $this->revision($request), $request->input('lines')));
    }

    public function submit(Request $request, int $stockCount): StockCountResource
    {
        $request->validate(['lines' => ['sometimes', 'array']]);

        return new StockCountResource($this->counts->record(
            $stockCount, $this->revision($request), $request->input('lines', []), submit: true,
        ));
    }

    public function recount(Request $request, int $stockCount): StockCountResource
    {
        return new StockCountResource($this->counts->recount($stockCount, $this->revision($request)));
    }

    public function approve(Request $request, int $stockCount): StockCountResource
    {
        $this->counts->visible()->findOrFail($stockCount);
        $data = $request->validate([
            'reason' => ['nullable', 'string'],
            'unit_costs' => ['sometimes', 'array'],
        ]);

        return new StockCountResource($this->posting(fn () => $this->counts->approve(
            $stockCount, $this->revision($request), $data['reason'] ?? null, $data['unit_costs'] ?? [],
        )));
    }

    private function revision(Request $request): int
    {
        $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $request->integer('revision');
    }
}
