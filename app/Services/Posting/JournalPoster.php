<?php

namespace App\Services\Posting;

use App\Enums\AuditAction;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\LineNotPostableException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\FiscalYearClose;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Services\Tax\TaxPeriodLockGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The single chokepoint for committing journal entries to the ledger.
 * Posting is atomic, balanced, respects the company lock date, and keeps every
 * line on the entry's own organization's accounts.
 * After post, a manual entry can still be corrected in place from the journal
 * form; source-linked entries stay owned by their document. Void remains the
 * way to cancel a posted entry.
 */
class JournalPoster
{
    public function __construct(
        protected AccountingAuditRecorder $auditRecorder,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected TaxPeriodLockGuard $taxLockGuard,
    ) {}

    /**
     * Post an entry to the ledger.
     *
     * Pass $recompute = false during bulk imports to skip the per-entry balance
     * recomputation (the dominant cost when posting thousands of entries); call
     * recomputeAccounts() once with all affected account ids when the batch is done.
     */
    public function post(JournalEntry $entry, bool $recompute = true): JournalEntry
    {
        return $this->commit($entry, $recompute, allowLockedYearEndClose: false);
    }

    /**
     * Post a year-end close on the fiscal year-end date even when that date is
     * already inside the company lock. Ordinary postings stay blocked.
     */
    public function postYearEndClose(JournalEntry $entry): JournalEntry
    {
        return $this->commit($entry, recompute: true, allowLockedYearEndClose: true);
    }

    /**
     * Void a year-end close on its locked year-end date. The reversal keeps the
     * close source so income reports continue to ignore both halves of the pair.
     */
    public function voidYearEndClose(JournalEntry $entry, CarbonImmutable $voidDate, ?string $memo = null): JournalEntry
    {
        return $this->reverse($entry, $voidDate, $memo, allowLockedYearEndClose: true);
    }

    private function lockEntry(JournalEntry $entry, bool $allowLockedYearEndClose): void
    {
        PostingGuard::lock($entry);

        if ($allowLockedYearEndClose) {
            $this->assertYearEndCloseEntry($entry);
        }

        // Period close/reopen takes an exclusive company lock. Read the current
        // lock date and hold it through commit, even inside a document transaction.
        $entry->load(['company' => fn ($company) => $company->sharedLock(), 'lines']);
    }

    private function commit(JournalEntry $entry, bool $recompute, bool $allowLockedYearEndClose): JournalEntry
    {
        return DB::transaction(function () use ($entry, $recompute, $allowLockedYearEndClose) {
            $this->lockEntry($entry, $allowLockedYearEndClose);

            if (PostingGuard::locked($entry)) {
                throw AlreadyPostedException::for((int) $entry->id);
            }

            if (! $entry->isBalanced()) {
                throw UnbalancedJournalException::from($entry->totalDebitsCents(), $entry->totalCreditsCents());
            }

            $entryDate = CarbonImmutable::parse($entry->entry_date);

            if (! $allowLockedYearEndClose && $entry->company->isLockedFor($entryDate)) {
                throw PeriodLockedException::for($entryDate, CarbonImmutable::parse($entry->company->lock_date));
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $entry->company_id,
                $entry->lines->pluck('tax_code_id')->all(),
                $entryDate,
            );

            $this->ensureLineAccountsInCompany($entry);

            // Different reversal drafts have different locks. Serialize on the
            // original too, before either draft (or a competing void) hits the GL.
            $original = null;
            if ($entry->reverses_entry_id !== null) {
                $original = JournalEntry::withoutGlobalScopes()
                    ->where('company_id', $entry->company_id)
                    ->lockForUpdate()
                    ->find($entry->reverses_entry_id);

                if (! $original || ! $original->isPosted()) {
                    throw new PostingValidationException(__('A reversal requires a posted entry in this organization.'));
                }

                $this->ensureNotReversed($original);
            }

            // No reconciliation check here: a new entry has no lines a completed
            // reconciliation has claimed, so a back-dated posting changes no
            // reconciliation — it shows up as uncleared on the account's next one.

            AuditMute::silence(fn () => $entry->forceFill([
                'is_posted' => true,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
            ])->save());

            if ($original !== null) {
                AuditMute::silence(fn () => $original->forceFill(['reversed_by_entry_id' => $entry->id])->save());
            }

            if ($recompute) {
                $this->recomputeAffectedAccounts($entry);
            }

            $entry = $entry->fresh(['lines.account']);

            $this->auditRecorder->record(
                (int) $entry->company_id,
                AuditAction::JournalEntryPosted,
                $entry,
                AccountingAuditRecorder::snapshotJournalEntry($entry),
                $entry,
            );

            return $entry;
        });
    }

    /**
     * Void a posted entry by writing a reversing entry dated today (or
     * the given date) that flips every line's debit/credit — and its foreign-
     * currency memo, so a voided foreign document leaves no foreign units
     * behind for the period-end revaluation or the AR/AP reconcilers to find.
     */
    public function void(JournalEntry $entry, ?CarbonImmutable $voidDate = null, ?string $memo = null): JournalEntry
    {
        return $this->reverse($entry, $voidDate, $memo, allowLockedYearEndClose: false);
    }

    private function ensureNotReversed(JournalEntry $entry): void
    {
        if ($entry->isVoided()) {
            throw new PostingValidationException(__('Entry is already voided.'));
        }

        if ($entry->reversed_by_entry_id !== null) {
            throw new PostingValidationException(__('Entry is already reversed.'));
        }
    }

    private function reverse(JournalEntry $entry, ?CarbonImmutable $voidDate, ?string $memo, bool $allowLockedYearEndClose): JournalEntry
    {
        return DB::transaction(function () use ($entry, $voidDate, $memo, $allowLockedYearEndClose) {
            $this->lockEntry($entry, $allowLockedYearEndClose);

            if (! $entry->isPosted()) {
                throw new \RuntimeException('Cannot void a draft entry. Delete it instead.');
            }

            $this->ensureNotReversed($entry);

            $voidDate ??= $entry->company->currentDateTime();

            if (! $allowLockedYearEndClose && $entry->company->isLockedFor($voidDate)) {
                throw PeriodLockedException::for($voidDate, CarbonImmutable::parse($entry->company->lock_date));
            }

            // Reversing a line a completed reconciliation has ticked would alter
            // its reconciled balance. An entry whose bank line was never cleared
            // (e.g. a stale outstanding cheque) may be voided freely: the original
            // and its reversal net out on the next reconciliation.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $entry->company_id, $entry->lines);

            $reversal = AuditMute::silence(fn () => JournalEntry::query()->create([
                'company_id' => $entry->company_id,
                'entry_no' => $this->nextEntryNo($entry),
                'entry_date' => $voidDate->toDateString(),
                'memo' => $memo ?? "Reversal of {$entry->entry_no}",
                'source_type' => $allowLockedYearEndClose ? FiscalYearClose::class : null,
                'source_id' => $allowLockedYearEndClose ? $entry->source_id : null,
                'reverses_entry_id' => $entry->id,
            ]));

            AuditMute::silence(function () use ($entry, $reversal): void {
                foreach ($entry->lines as $i => $line) {
                    $reversal->lines()->create($line->reversingAttributes($i));
                }
            });

            $reversal->refresh();

            if ($allowLockedYearEndClose) {
                $this->postYearEndClose($reversal);
            } else {
                $this->post($reversal);
            }

            AuditMute::silence(fn () => $entry->forceFill([
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
                'reversed_by_entry_id' => $reversal->id,
            ])->save());

            $original = $entry->fresh(['lines.account']);

            $this->auditRecorder->record(
                (int) $original->company_id,
                AuditAction::JournalEntryVoided,
                $original,
                [
                    'original' => AccountingAuditRecorder::snapshotJournalEntry($original),
                    'reversal_entry_id' => (int) $reversal->id,
                    'reversal_entry_no' => $reversal->entry_no,
                ],
                $original,
            );

            return $reversal->fresh(['lines.account']);
        });
    }

    protected function recomputeAffectedAccounts(JournalEntry $entry): void
    {
        $this->recomputeAccounts($entry->lines->pluck('account_id')->all());
    }

    /**
     * Guard an in-place overwrite of a posted manual entry's lines (the journal
     * form's "Save changes" and the API's PUT). The rewrite deletes every line,
     * so it is refused when the entry sits in, or would move into, a locked
     * period, or when a completed reconciliation has ticked one of its lines.
     */
    public function ensurePostedEntryEditable(JournalEntry $entry, CarbonImmutable $newDate): void
    {
        $entry->loadMissing('lines', 'company');

        foreach ([CarbonImmutable::parse($entry->entry_date), $newDate] as $date) {
            if ($entry->company->isLockedFor($date)) {
                throw PeriodLockedException::for($date, CarbonImmutable::parse($entry->company->lock_date));
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $entry->company_id,
                $entry->lines->pluck('tax_code_id')->all(),
                $date,
            );
        }

        $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $entry->company_id, $entry->lines);
    }

    /**
     * Refuse an entry with a line on another organization's account. A journal
     * line carries no company_id — it belongs to an organization only through
     * its entry — so nothing else stops a line from moving another
     * organization's balances and reports. post() runs this for every entry;
     * whatever rewrites a posted entry's lines in place (a document's repost(),
     * the opening-balance entry, an edit to a manual entry) calls it once the
     * lines are rebuilt, inside its transaction.
     *
     * It reads the saved lines rather than the loaded relation, so a line added
     * after the entry was loaded is checked too.
     *
     * @throws PostingValidationException
     */
    public function ensureLineAccountsInCompany(JournalEntry $entry): void
    {
        $foreign = JournalLine::query()
            ->where('journal_entry_id', $entry->id)
            ->whereNotExists(fn (QueryBuilder $accounts) => $accounts->select('accounts.id')
                ->from('accounts')
                ->whereColumn('accounts.id', 'journal_lines.account_id')
                ->where('accounts.company_id', $entry->company_id))
            ->exists();

        if ($foreign) {
            throw new PostingValidationException(__('A line uses an account that belongs to another organization.'));
        }

        // Reversals may repeat a historical parent-account line so an old entry can still be voided.
        if ($entry->reverses_entry_id !== null) {
            return;
        }

        $parent = JournalLine::query()
            ->where('journal_entry_id', $entry->id)
            ->whereExists(fn (QueryBuilder $children) => $children->select('accounts.id')
                ->from('accounts')
                ->whereColumn('accounts.parent_id', 'journal_lines.account_id'))
            ->exists();

        if ($parent) {
            throw new LineNotPostableException(__('A line uses a parent account. Post to a sub-account instead.'));
        }

        $this->ensureLinesPostable($entry);
    }

    /**
     * The chart-of-accounts tree rules for a new posting: no line on a main
     * (group) account or a frozen one, a cost center on every line whose account
     * requires one, and only this organization's non-group cost centers.
     *
     * @throws LineNotPostableException
     */
    private function ensureLinesPostable(JournalEntry $entry): void
    {
        $lines = JournalLine::query()
            ->where('journal_entry_id', $entry->id)
            ->with(['account', 'costCenter'])
            ->get();

        foreach ($lines as $line) {
            $account = $line->account;

            if ($account === null) {
                continue;
            }

            $label = "{$account->code} — {$account->displayName()}";

            if ($account->is_group) {
                throw new LineNotPostableException(__('Account :account is a main account. Post to one of its sub-accounts instead.', ['account' => $label]));
            }

            if ($account->is_frozen) {
                throw new LineNotPostableException(__('Account :account is frozen and accepts no new entries.', ['account' => $label]));
            }

            $center = $line->costCenter;

            if ($center === null && $line->cost_center_id !== null) {
                throw new LineNotPostableException(__('A line uses a cost center that does not exist.'));
            }

            if ($center === null) {
                if ($account->requires_cost_center) {
                    throw new LineNotPostableException(__('Account :account requires a cost center.', ['account' => $label]));
                }

                continue;
            }

            if ((int) $center->company_id !== (int) $entry->company_id) {
                throw new PostingValidationException(__('A line uses a cost center that belongs to another organization.'));
            }

            if ($center->is_group) {
                throw new LineNotPostableException(__('Cost center :center is a main cost center. Choose one of its sub-centers.', ['center' => $center->label()]));
            }
        }
    }

    /**
     * Recompute cached balances for the given account ids. Used after a bulk
     * post() loop that skipped per-entry recomputation.
     *
     * @param  list<int>  $accountIds
     */
    public function recomputeAccounts(array $accountIds): void
    {
        foreach (array_unique($accountIds) as $id) {
            Account::withoutGlobalScopes()->find($id)?->recomputeBalance();
        }
    }

    protected function nextEntryNo(JournalEntry $original): string
    {
        return 'REV-'.$original->entry_no.'-'.now()->format('YmdHis');
    }

    private function assertYearEndCloseEntry(JournalEntry $entry): void
    {
        if (! $this->isYearEndCloseEntry($entry)) {
            throw new \RuntimeException('Only a year-end close entry can post through the locked year-end path.');
        }
    }

    private function isYearEndCloseEntry(JournalEntry $entry): bool
    {
        return $entry->source_type === FiscalYearClose::class;
    }
}
