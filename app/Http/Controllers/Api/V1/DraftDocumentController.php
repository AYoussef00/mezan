<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Posting\PostedRecordLockedException;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

abstract class DraftDocumentController extends ApiController implements HasMiddleware
{
    public static function middleware(): array
    {
        // Fail before an update FormRequest can return 422 for the payload.
        // All three write paths recheck the persisted state under row lock.
        return [
            new Middleware(static function (Request $request, Closure $next) {
                foreach ($request->route()->parameters() as $document) {
                    if (! $document instanceof Model) {
                        continue;
                    }

                    if ($document->status?->value !== 'draft' || $document->journal_entry_id !== null || $document->posted_at !== null) {
                        throw new PostedRecordLockedException;
                    }
                }

                return $next($request);
            }, only: ['update', 'post', 'destroy']),
        ];
    }
}
