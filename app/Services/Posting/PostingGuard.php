<?php

namespace App\Services\Posting;

use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\JournalEntry;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class PostingGuard
{
    /**
     * Reload the row under lock. Callers decide which exception a posted row raises.
     */
    public static function lock(Model $model): Model
    {
        $locked = $model->newQueryWithoutScopes()
            ->whereKey($model->getKey())
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            throw (new ModelNotFoundException)->setModel($model::class, [$model->getKey()]);
        }

        $model->setRawAttributes($locked->getAttributes(), true);
        $model->exists = true;
        $model->syncOriginal();

        return $model;
    }

    /**
     * Serialize draft edits, deletes and first posting on the persisted row.
     * A stale in-memory draft cannot overwrite a row another request already posted.
     */
    public static function lockDraft(Model $model): Model
    {
        self::lock($model);

        if (self::locked($model)) {
            throw new PostedRecordLockedException;
        }

        return $model;
    }

    public static function locked(Model $model): bool
    {
        if ($model instanceof JournalEntry) {
            return $model->isPosted() || $model->isVoided() || $model->posted_at !== null;
        }

        $attributes = $model->getAttributes();

        if (($attributes['journal_entry_id'] ?? null) !== null
            || ($attributes['posted_at'] ?? null) !== null
            || ($attributes['voided_at'] ?? null) !== null) {
            return true;
        }

        if (! array_key_exists('status', $attributes) || $attributes['status'] === null) {
            return false;
        }

        $status = $attributes['status'];
        if ($status instanceof BackedEnum) {
            $status = $status->value;
        }

        return $status !== 'draft';
    }
}
