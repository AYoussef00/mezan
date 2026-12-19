<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Banking\SaveDeposit;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreDepositRequest;
use App\Http\Requests\Api\V1\UpdateDepositRequest;
use App\Http\Resources\Api\V1\DepositResource;
use App\Models\Deposit;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\PostingGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DepositController extends DraftDocumentController
{
    use AppliesApiListFilters;

    public function __construct(protected DepositPoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Deposit::query()->with('lines');

        $this->applyApiListFilters($query, $request, [
            'date_column' => 'deposit_date',
            'search' => ['deposit_no', 'memo'],
            'sortable' => ['deposit_date', 'deposit_no', 'amount_cents', 'id'],
        ]);

        return DepositResource::collection($this->paginateApi($query, $request));
    }

    public function show(Deposit $deposit): DepositResource
    {
        return new DepositResource($deposit->load('lines'));
    }

    public function store(StoreDepositRequest $request): JsonResponse
    {
        $data = $request->validated();

        $deposit = $this->posting(function () use ($data, $request): Deposit {
            $deposit = app(SaveDeposit::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($deposit);
            }

            return $deposit->fresh(['lines']);
        });

        return (new DepositResource($deposit))->response()->setStatusCode(201);
    }

    public function update(UpdateDepositRequest $request, Deposit $deposit): DepositResource
    {
        $deposit = $this->posting(fn () => app(SaveDeposit::class)
            ->handle($request->validated(), $deposit)->fresh(['lines']));

        return new DepositResource($deposit);
    }

    public function post(Deposit $deposit): DepositResource
    {
        $deposit = $this->posting(function () use ($deposit): Deposit {
            $this->poster->post($deposit);

            return $deposit->fresh(['lines']);
        });

        return new DepositResource($deposit);
    }

    public function destroy(Deposit $deposit): JsonResponse
    {
        $this->posting(function () use ($deposit): void {
            PostingGuard::lockDraft($deposit);
            $deposit->lines()->delete();
            $deposit->delete();
        });

        return response()->json(null, 204);
    }
}
