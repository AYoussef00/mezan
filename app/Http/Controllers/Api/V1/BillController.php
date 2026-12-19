<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Purchasing\SaveBill;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreBillRequest;
use App\Http\Requests\Api\V1\UpdateBillRequest;
use App\Http\Resources\Api\V1\BillResource;
use App\Models\Bill;
use App\Services\Posting\BillPoster;
use App\Services\Posting\PostingGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BillController extends DraftDocumentController
{
    use AppliesApiListFilters;

    public function __construct(protected BillPoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Bill::query()->with('lines');

        $this->applyApiListFilters($query, $request, [
            'date_column' => 'bill_date',
            'search' => ['bill_no', 'vendor_reference', 'memo'],
            'sortable' => ['bill_date', 'due_date', 'bill_no', 'total_cents', 'id'],
        ]);

        if ($request->filled('bill_type')) {
            $query->where('bill_type', $request->string('bill_type'));
        }

        return BillResource::collection($this->paginateApi($query, $request));
    }

    public function show(Bill $bill): BillResource
    {
        return new BillResource($bill->load('lines'));
    }

    public function store(StoreBillRequest $request): JsonResponse
    {
        $data = $request->validated();

        $bill = $this->posting(function () use ($data, $request): Bill {
            $bill = app(SaveBill::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($bill);
            }

            return $bill->fresh(['lines']);
        });

        return (new BillResource($bill))->response()->setStatusCode(201);
    }

    public function update(UpdateBillRequest $request, Bill $bill): BillResource
    {
        $bill = $this->posting(fn () => app(SaveBill::class)
            ->handle($request->validated(), $bill)->fresh(['lines']));

        return new BillResource($bill);
    }

    public function post(Bill $bill): BillResource
    {
        $bill = $this->posting(function () use ($bill): Bill {
            $this->poster->post($bill);

            return $bill->fresh(['lines']);
        });

        return new BillResource($bill);
    }

    public function destroy(Bill $bill): JsonResponse
    {
        $this->posting(function () use ($bill): void {
            PostingGuard::lockDraft($bill);
            $bill->lines()->delete();
            $bill->delete();
        });

        return response()->json(null, 204);
    }
}
