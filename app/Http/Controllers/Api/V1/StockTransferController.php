<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Inventory\ProcessStockTransfer;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Resources\Api\V1\StockTransferResource;
use App\Models\StockTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class StockTransferController extends ApiController
{
    use AppliesApiListFilters;

    public function __construct(private readonly ProcessStockTransfer $process) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($this->company()->usesInventory(), 403);
        $request->validate(['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d']);
        $query = StockTransfer::visible($this->company())->with('lines');
        $this->applyApiListFilters($query, $request, [
            'date_column' => 'transfer_date',
            'search' => ['transfer_no', 'notes'],
            'sortable' => ['id', 'transfer_date', 'transfer_no', 'status'],
        ]);

        return StockTransferResource::collection($this->paginateApi($query, $request));
    }

    public function show(StockTransfer $stockTransfer): StockTransferResource
    {
        abort_unless($this->company()->usesInventory(), 403);
        $document = StockTransfer::visible($this->company())->with(['lines', 'events.shipmentLines'])->findOrFail($stockTransfer->id);

        return new StockTransferResource($document);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->write($request, 'create')->response()->setStatusCode(201);
    }

    public function update(Request $request, StockTransfer $stockTransfer): StockTransferResource
    {
        return $this->write($request, 'update', $stockTransfer->id);
    }

    public function transition(Request $request, StockTransfer $stockTransfer, string $action): StockTransferResource
    {
        return $this->write($request, $action, $stockTransfer->id);
    }

    private function write(Request $request, string $action, ?int $id = null): StockTransferResource
    {
        $transfer = $this->process->handle(
            $this->company(), $action, $request->all(), $request->header('Idempotency-Key', ''), $id,
        );

        return new StockTransferResource($transfer->load(['lines', 'events.shipmentLines']));
    }
}
