<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounting\DeleteDraftJournalEntry;
use App\Actions\Accounting\SaveJournalEntry;
use App\Exceptions\Posting\LinkedJournalEntryException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreJournalEntryRequest;
use App\Http\Requests\Api\V1\UpdateJournalEntryRequest;
use App\Http\Resources\Api\V1\JournalEntryResource;
use App\Models\JournalEntry;
use App\Services\Posting\JournalPoster;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class JournalEntryController extends ApiController implements HasMiddleware
{
    use AppliesApiListFilters;

    public function __construct(protected JournalPoster $poster) {}

    public static function middleware(): array
    {
        // A partial PATCH must conflict before draft validation requires lines.
        // SaveJournalEntry rechecks the persisted entry under lock.
        return [
            new Middleware(static function (Request $request, Closure $next) {
                $entry = $request->route('journalEntry');
                if ($entry->isPosted() || $entry->isVoided() || $entry->posted_at !== null || $entry->posted_by_user_id !== null) {
                    throw new PostedRecordLockedException;
                }

                return $next($request);
            }, only: ['update']),
        ];
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = JournalEntry::query()->with('lines');

        $this->applyApiListFilters($query, $request, [
            'status_column' => null,
            'date_column' => 'entry_date',
            'search' => ['entry_no', 'memo'],
            'sortable' => ['entry_date', 'entry_no', 'id'],
            'default_sort' => ['entry_date', 'desc'],
        ]);

        return JournalEntryResource::collection($this->paginateApi($query, $request));
    }

    public function show(JournalEntry $journalEntry): JournalEntryResource
    {
        return new JournalEntryResource($journalEntry->load('lines'));
    }

    public function store(StoreJournalEntryRequest $request): JsonResponse
    {
        $data = $request->validated();

        $entry = $this->posting(function () use ($data, $request): JournalEntry {
            $entry = app(SaveJournalEntry::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($entry);
            }

            return $entry->fresh(['lines']);
        });

        return (new JournalEntryResource($entry))->response()->setStatusCode(201);
    }

    public function update(UpdateJournalEntryRequest $request, JournalEntry $journalEntry): JournalEntryResource
    {
        try {
            $entry = $this->posting(fn () => app(SaveJournalEntry::class)
                ->handle($request->validated(), $journalEntry)->load('lines'));
        } catch (LinkedJournalEntryException $e) {
            $this->conflict($e->getMessage());
        }

        return new JournalEntryResource($entry);
    }

    /**
     * Post a draft entry. Already-posted entries have no repost path.
     */
    public function post(JournalEntry $journalEntry): JournalEntryResource
    {
        if ($journalEntry->isVoided()) {
            $this->conflict('A voided journal entry cannot be posted.');
        }

        if ($journalEntry->isPosted()) {
            $this->conflict('This entry is already posted.');
        }

        $entry = $this->posting(function () use ($journalEntry): JournalEntry {
            $this->poster->post($journalEntry);

            return $journalEntry->fresh(['lines']);
        });

        return new JournalEntryResource($entry);
    }

    /**
     * Only drafts can be deleted. A reversal requires an explicit action.
     */
    public function destroy(JournalEntry $journalEntry): JsonResponse
    {
        app(DeleteDraftJournalEntry::class)->handle($journalEntry);

        return response()->json(null, 204);
    }
}
