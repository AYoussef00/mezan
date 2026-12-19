<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sales\SaveReceipt;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreReceiptRequest;
use App\Http\Requests\Api\V1\UpdateReceiptRequest;
use App\Http\Resources\Api\V1\ReceiptResource;
use App\Models\CustomerReceipt;
use App\Services\Posting\PostingGuard;
use App\Services\Posting\ReceiptPoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReceiptController extends DraftDocumentController
{
    use AppliesApiListFilters;

    public function __construct(protected ReceiptPoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = CustomerReceipt::query()->with(ReceiptResource::RELATIONS);

        $this->applyApiListFilters($query, $request, [
            'date_column' => 'receipt_date',
            'search' => ['receipt_no', 'reference', 'memo'],
            'sortable' => ['receipt_date', 'receipt_no', 'amount_cents', 'id'],
        ]);

        return ReceiptResource::collection($this->paginateApi($query, $request));
    }

    public function show(CustomerReceipt $receipt): ReceiptResource
    {
        return new ReceiptResource($receipt->load(ReceiptResource::RELATIONS));
    }

    public function store(StoreReceiptRequest $request): JsonResponse
    {
        $data = $request->validated();

        $receipt = $this->posting(function () use ($data, $request): CustomerReceipt {
            $receipt = app(SaveReceipt::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($receipt);
            }

            return $receipt->fresh(ReceiptResource::RELATIONS);
        });

        return (new ReceiptResource($receipt))->response()->setStatusCode(201);
    }

    public function update(UpdateReceiptRequest $request, CustomerReceipt $receipt): ReceiptResource
    {
        $receipt = $this->posting(fn () => app(SaveReceipt::class)
            ->handle($request->validated(), $receipt)->fresh(ReceiptResource::RELATIONS));

        return new ReceiptResource($receipt);
    }

    public function post(CustomerReceipt $receipt): ReceiptResource
    {
        $receipt = $this->posting(function () use ($receipt): CustomerReceipt {
            $this->poster->post($receipt);

            return $receipt->fresh(ReceiptResource::RELATIONS);
        });

        return new ReceiptResource($receipt);
    }

    public function destroy(CustomerReceipt $receipt): JsonResponse
    {
        $this->posting(function () use ($receipt): void {
            PostingGuard::lockDraft($receipt);
            $receipt->applications()->delete();
            $receipt->delete();
        });

        return response()->json(null, 204);
    }
}
