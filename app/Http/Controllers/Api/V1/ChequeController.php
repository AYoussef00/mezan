<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Banking\SaveCheque;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreChequeRequest;
use App\Http\Requests\Api\V1\UpdateChequeRequest;
use App\Http\Resources\Api\V1\ChequeResource;
use App\Models\Cheque;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\PostingGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ChequeController extends DraftDocumentController
{
    use AppliesApiListFilters;

    public function __construct(protected ChequePoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Cheque::query()->with('lines');

        $this->applyApiListFilters($query, $request, [
            'date_column' => 'cheque_date',
            'search' => ['cheque_no', 'payee_name', 'memo'],
            'sortable' => ['cheque_date', 'cheque_no', 'amount_cents', 'id'],
        ]);

        return ChequeResource::collection($this->paginateApi($query, $request));
    }

    public function show(Cheque $cheque): ChequeResource
    {
        return new ChequeResource($cheque->load('lines'));
    }

    public function store(StoreChequeRequest $request): JsonResponse
    {
        $data = $request->validated();

        $cheque = $this->posting(function () use ($data, $request): Cheque {
            $cheque = app(SaveCheque::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($cheque);
            }

            return $cheque->fresh(['lines']);
        });

        return (new ChequeResource($cheque))->response()->setStatusCode(201);
    }

    public function update(UpdateChequeRequest $request, Cheque $cheque): ChequeResource
    {
        $cheque = $this->posting(fn () => app(SaveCheque::class)
            ->handle($request->validated(), $cheque)->fresh(['lines']));

        return new ChequeResource($cheque);
    }

    public function post(Cheque $cheque): ChequeResource
    {
        $cheque = $this->posting(function () use ($cheque): Cheque {
            $this->poster->post($cheque);

            return $cheque->fresh(['lines']);
        });

        return new ChequeResource($cheque);
    }

    public function destroy(Cheque $cheque): JsonResponse
    {
        $this->posting(function () use ($cheque): void {
            PostingGuard::lockDraft($cheque);
            $cheque->lines()->delete();
            $cheque->delete();
        });

        return response()->json(null, 204);
    }
}
