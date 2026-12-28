<?php

namespace App\Actions\Accounting;

use App\Exceptions\Posting\LinkedJournalEntryException;
use App\Models\JournalEntry;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\PostingGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Permanently removes a manual journal entry that was never posted. Shared by
 * the journal show page and the API.
 *
 * A draft has never touched the general ledger, so there is nothing to reverse:
 * the entry and its lines are simply deleted. Posted entries are refused — they
 * are unwound with {@see JournalPoster::void()}, which keeps the original and a
 * reversing entry as a permanent record. Source-linked entries are refused too,
 * because the originating document (Deposit, Invoice, …) owns them.
 *
 * Lines are deleted one model at a time (not a bulk query) so the audit observer
 * records each removal alongside the entry's own journal_entry.deleted row.
 */
final class DeleteDraftJournalEntry
{
    public function handle(JournalEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            PostingGuard::lockDraft($entry);

            if ($entry->source_type !== null) {
                throw LinkedJournalEntryException::for($entry);
            }

            $attachments = $entry->attachments()->get();
            $attachments->each->delete();

            $entry->lines()->get()->each->delete();
            $entry->delete();

            // Files can't be rolled back, so they go only once the rows are gone.
            DB::afterCommit(function () use ($attachments): void {
                foreach ($attachments as $attachment) {
                    Storage::disk($attachment->disk)->delete($attachment->path);
                }
            });
        });
    }
}
