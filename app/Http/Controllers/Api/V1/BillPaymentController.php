<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Purchasing\SaveBillPayment;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreBillPaymentRequest;
use App\Http\Requests\Api\V1\UpdateBillPaymentRequest;
use App\Http\Resources\Api\V1\BillPaymentResource;
use App\Models\BillPayment;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\PostingGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BillPaymentController extends DraftDocumentController
{
    use AppliesApiListFilters;

    public function __construct(protected BillPaymentPoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = BillPayment::query()->with('applications');

        $this->applyApiListFilters($query, $request, [
            'date_column' => 'payment_date',
            'search' => ['payment_no', 'reference', 'memo'],
            'sortable' => ['payment_date', 'payment_no', 'amount_cents', 'id'],
        ]);

        return BillPaymentResource::collection($this->paginateApi($query, $request));
    }

    public function show(BillPayment $billPayment): BillPaymentResource
    {
        return new BillPaymentResource($billPayment->load('applications'));
    }

    public function store(StoreBillPaymentRequest $request): JsonResponse
    {
        $data = $request->validated();

        $payment = $this->posting(function () use ($data, $request): BillPayment {
            $payment = app(SaveBillPayment::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($payment);
            }

            return $payment->fresh(['applications']);
        });

        return (new BillPaymentResource($payment))->response()->setStatusCode(201);
    }

    public function update(UpdateBillPaymentRequest $request, BillPayment $billPayment): BillPaymentResource
    {
        $billPayment = $this->posting(fn () => app(SaveBillPayment::class)
            ->handle($request->validated(), $billPayment)->fresh(['applications']));

        return new BillPaymentResource($billPayment);
    }

    public function post(BillPayment $billPayment): BillPaymentResource
    {
        $billPayment = $this->posting(function () use ($billPayment): BillPayment {
            $this->poster->post($billPayment);

            return $billPayment->fresh(['applications']);
        });

        return new BillPaymentResource($billPayment);
    }

    public function destroy(BillPayment $billPayment): JsonResponse
    {
        $this->posting(function () use ($billPayment): void {
            PostingGuard::lockDraft($billPayment);
            $billPayment->applications()->delete();
            $billPayment->delete();
        });

        return response()->json(null, 204);
    }
}
