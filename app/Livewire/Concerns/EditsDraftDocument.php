<?php

namespace App\Livewire\Concerns;

use App\Exceptions\Posting\PostedRecordLockedException;
use App\Services\Posting\PostingGuard;
use Closure;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

trait EditsDraftDocument
{
    protected function redirectIfPosted(Model $document, string $route, string $parameter): bool
    {
        if ($document->status?->value === 'draft' && $document->journal_entry_id === null && $document->posted_at === null) {
            return false;
        }

        Flux::toast(variant: 'danger', text: __('This document is locked. Only drafts can be edited.'));
        $this->redirectRoute($route, ['company' => $this->company->slug, $parameter => $document->getKey()], navigate: true);

        return true;
    }

    /**
     * Hold the draft through inline contact writes, validation, and posting.
     * The actions also lock independently for callers outside these forms.
     */
    protected function withDraftLock(Closure $write, string $field = 'lines'): bool
    {
        $document = $this->editLockRecord();
        if (! $document?->exists) {
            $write();

            return true;
        }

        try {
            DB::transaction(function () use ($document, $write): void {
                PostingGuard::lockDraft($document);
                $write();
            });
        } catch (PostedRecordLockedException $e) {
            $this->addError($field, $e->getMessage());

            return false;
        }

        return true;
    }
}
