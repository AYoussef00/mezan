<?php

namespace App\Services\OpeningBalances;

use App\Actions\Purchasing\PostVendorOpeningBalance;
use App\Actions\Sales\PostCustomerOpeningBalance;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Services\Accounting\OpeningBalanceAccountResolver;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\VendorCreditPoster;
use Carbon\CarbonImmutable;
use RuntimeException;

/** Post the complete opening set once. Never update or reverse existing journals. */
class OpeningBalanceJournalSynchronizer
{
    use PostsOpeningDetails;

    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected OpeningBalanceAccountResolver $openingBalanceAccounts,
        protected OpeningBalanceStatusBuilder $status,
        protected PostCustomerOpeningBalance $invoices,
        protected PostVendorOpeningBalance $bills,
        protected CreditMemoPoster $creditMemoPoster,
        protected VendorCreditPoster $vendorCreditPoster,
        protected ChequePoster $chequePoster,
        protected DepositPoster $depositPoster,
        protected DocumentNumberGenerator $numbers,
    ) {}

    public function finalize(OpeningBalanceState $state, ?string $reviewedRevision = null): ?JournalEntry
    {
        return $state->withDraft(function (OpeningBalanceState $draft) use ($reviewedRevision) {
            $company = $draft->company;
            $asOf = $draft->asOf();
            $this->checkDate($draft, $asOf);
            $obe = $this->openingBalanceAccounts->resolveOrFail((int) $company->id);
            if ($obe->trashed() || ! $obe->is_active || ! $company->isHomeCurrency($obe->currency_code)) {
                throw new RuntimeException('Review the Opening Balance Equity account before finalizing.');
            }

            $draft->setRelation('rows', $draft->rows()->withoutGlobalScopes()->lockForUpdate()->get());
            // Explicit references first so generated numbers cannot claim them.
            $draft->setRelation('details', $draft->details()->withoutGlobalScopes()
                ->orderByRaw('document_no IS NULL')->orderBy('id')->lockForUpdate()->get());
            $accounts = Account::query()->where('company_id', $company->id)->where('is_active', true)
                ->whereIn('id', $draft->rows->pluck('account_id'))->lockForUpdate()->get()->keyBy('id');
            foreach ($draft->rows as $row) {
                $account = $accounts->get($row->account_id);
                if (! $account || (int) $row->company_id !== (int) $company->id
                    || $row->debit_cents < 0 || $row->credit_cents < 0 || ($row->debit_cents && $row->credit_cents)) {
                    throw new RuntimeException('Review the trial balance: invalid account or debit/credit amounts.');
                }
                $row->setRelation('account', $account);
            }

            $contacts = [];
            foreach ($draft->details as $row) {
                if ((int) $row->company_id !== (int) $company->id) {
                    throw new RuntimeException('Opening detail belongs to another company.');
                }
                $service = match ($row->kind) {
                    'ar' => app(CustomerOpeningBalanceSync::class),
                    'ap' => app(VendorOpeningBalanceSync::class),
                    'cheque' => app(OutstandingChequeSync::class),
                    'deposit' => app(DepositInTransitSync::class),
                    default => throw new RuntimeException('Unknown opening detail type.'),
                };
                if ($service instanceof ContactBalanceDraft) {
                    $contacts[$row->id] = $service->validate($draft, $row);
                } else {
                    $service->validate($draft, $row);
                    $this->checkDate($draft, $row->item_date);
                }
            }

            $plan = $this->status->build($draft);
            if ($reviewedRevision !== null && ! hash_equals($plan['revision'], $reviewedRevision)) {
                throw new RuntimeException('Opening balances changed. Review the updated preview before finalizing.');
            }
            if ($plan['errors']) {
                throw new RuntimeException(implode(' ', $plan['errors']));
            }
            foreach ($draft->details as $row) {
                $amount = $row->amount_cents;
                $number = $row->document_no;
                match ($row->kind) {
                    'ar' => $amount > 0
                        ? $this->invoices->handle($contacts[$row->id], $amount, $asOf, $number)
                        : $this->createOpeningCreditMemo($contacts[$row->id], -$amount, $asOf, $number),
                    'ap' => $amount > 0
                        ? $this->bills->handle($contacts[$row->id], $amount, $asOf, $number)
                        : $this->createOpeningVendorCredit($contacts[$row->id], -$amount, $asOf, $number),
                    'cheque' => $this->postCheque($draft, $row, $obe),
                    'deposit' => $this->postDeposit($draft, $row, $obe),
                };
            }
            $lines = $plan['lines'];
            $entry = $lines ? $this->createEntry($draft, $lines, -array_sum($lines), $obe, $asOf) : null;
            if ($entry) {
                $this->stampBankLinesCleared($entry, $asOf);
                $entry->refresh();
            }

            $draft->details()->delete();
            $draft->unsetRelation('details');
            $draft->forceFill([
                'status' => OpeningBalanceState::STATUS_FINALIZED,
                'journal_entry_id' => $entry?->id, 'applied_at' => now(), 'apply_error' => null,
            ])->save();
            // Fail closed if a poster, FX rounding or existing activity disagrees with the preview.
            if ($this->status->build($draft)['errors']) {
                throw new RuntimeException('Posted balances did not match the opening targets. No changes were saved.');
            }
            $previousLock = $company->lock_date?->toDateString();
            $company->update(['lock_date' => $asOf->toDateString()]);
            $this->auditRecorder->record((int) $company->id, AuditAction::OpeningBalanceApplied, $draft, [
                'as_of_date' => $asOf->toDateString(), 'journal_entry_id' => $entry?->id,
                'journal_before' => null, 'journal_after' => $entry ? AccountingAuditRecorder::snapshotJournalEntry($entry) : null,
            ], $entry);
            $this->auditRecorder->record((int) $company->id, AuditAction::PeriodLockChanged, $company, [
                'from' => $previousLock, 'to' => $asOf->toDateString(), 'reason' => 'opening_balances_finalized',
            ]);

            return $entry;
        });
    }

    private function checkDate(OpeningBalanceState $draft, CarbonImmutable $date): void
    {
        if ($draft->company->isInClosedPeriod($date)) {
            throw PeriodLockedException::for($date, $draft->company->lock_date);
        }
    }

    /**
     * @param  array<int, int>  $lines
     */
    protected function createEntry(OpeningBalanceState $state, array $lines, int $plug, Account $obe, CarbonImmutable $asOf): JournalEntry
    {
        $entry = JournalEntry::withoutGlobalScopes()->create([
            'company_id' => $state->company_id,
            'entry_no' => $this->entryNumbers->next($state->company),
            'entry_date' => $asOf->toDateString(),
            'memo' => 'Opening balances — finalized trial balance',
            'source_type' => OpeningBalanceState::class,
            'source_id' => $state->id,
        ]);

        $this->writeLines($entry, $lines, $plug, $obe);

        $entry->refresh();

        // post() enforces balance, the period lock, the reconciliation lock,
        // recomputes balances and records the JournalEntryPosted audit row.
        $this->journalPoster->post($entry);

        return $entry->fresh(['lines']);
    }

    /**
     * @param  array<int, int>  $lines
     */
    protected function writeLines(JournalEntry $entry, array $lines, int $plug, Account $obe): void
    {
        $accounts = Account::withoutGlobalScopes()
            ->whereIn('id', array_keys($lines))
            ->get(['id', 'code', 'name'])
            ->keyBy('id');

        // Keep a stable account-code order.
        uksort($lines, fn (int $a, int $b) => strcmp(
            (string) ($accounts[$a]->code ?? $a),
            (string) ($accounts[$b]->code ?? $b),
        ));

        $order = 0;

        foreach ($lines as $accountId => $signed) {
            $account = $accounts[$accountId] ?? null;

            $entry->lines()->create([
                'account_id' => $accountId,
                'debit_cents' => max($signed, 0),
                'credit_cents' => max(-$signed, 0),
                'memo' => $account ? "Opening balance target: {$account->code} — {$account->name}" : 'Opening balance target',
                'line_order' => $order++,
            ]);
        }

        if ($plug !== 0) {
            $entry->lines()->create([
                'account_id' => $obe->id,
                'debit_cents' => max($plug, 0),
                'credit_cents' => max(-$plug, 0),
                'memo' => 'Opening Balance Equity (plug to balance)',
                'line_order' => $order,
            ]);
        }
    }

    /**
     * Stamp the entry's bank / credit-card lines cleared (with no
     * reconciliation id) so BankReconciliationService::begin() auto-marks them
     * as "legacy cleared" on the account's first reconciliation.
     */
    protected function stampBankLinesCleared(JournalEntry $entry, CarbonImmutable $asOf): void
    {
        $bankish = Account::withoutGlobalScopes()
            ->whereIn('id', $entry->lines()->pluck('account_id'))
            ->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value])
            ->pluck('id');

        if ($bankish->isEmpty()) {
            return;
        }

        $entry->lines()
            ->whereIn('account_id', $bankish)
            ->whereNull('bank_reconciliation_id')
            ->update(['cleared_at' => $asOf]);
    }
}
