<?php

namespace App\Actions\Accounting;

use App\Exceptions\Posting\LinkedJournalEntryException;
use App\Models\BankReconciliation;
use App\Models\JournalEntry;
use App\Services\Posting\PostingGuard;
use App\Services\Reconciliation\BankReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Edits a draft's date, number and memo without replacing its lines.
 * Posted headers are locked even for reconciliation adjustments.
 *
 * Expected $data shape:
 *   entry_no:   ?string  (empty → unchanged)
 *   entry_date: string
 *   memo:       ?string
 */
final class UpdateJournalEntryHeader
{
    public function __construct(
        private readonly BankReconciliationService $reconciliations,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(JournalEntry $entry, array $data): JournalEntry
    {
        return DB::transaction(function () use ($entry, $data): JournalEntry {
            PostingGuard::lockDraft($entry);

            if (! $entry->isEditableInJournal()) {
                throw LinkedJournalEntryException::for($entry);
            }

            $header = [
                'entry_date' => CarbonImmutable::parse($data['entry_date'])->toDateString(),
                'memo' => ($data['memo'] ?? null) ?: null,
            ];

            if (! empty($data['entry_no'])) {
                $header['entry_no'] = (string) $data['entry_no'];
            }

            $entry->update($header);

            if ($entry->source_type === BankReconciliation::class) {
                $this->reconciliations->syncAdjustmentEntry($entry);
            }

            return $entry->fresh(['lines.account']);
        });
    }
}
