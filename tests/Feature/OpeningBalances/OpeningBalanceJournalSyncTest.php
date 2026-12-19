<?php

use App\Actions\Accounting\MergeAccounts;
use App\Actions\Accounting\PostAccountOpeningBalance;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceRow;
use App\Models\OpeningBalanceState;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\OpeningBalances\OpeningBalanceJournalSynchronizer;
use App\Services\OpeningBalances\OpeningBalanceStatusBuilder;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->state = OpeningBalanceState::create([
        'company_id' => $this->company->id,
        'as_of_date' => '2026-06-30',
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function obAccount(string $code): Account
{
    return Account::query()->where('code', $code)->firstOrFail();
}

function obTarget(OpeningBalanceState $state, string $code, int $debit = 0, int $credit = 0): OpeningBalanceRow
{
    return OpeningBalanceRow::updateOrCreate(
        ['opening_balance_state_id' => $state->id, 'account_id' => obAccount($code)->id],
        ['company_id' => $state->company_id, 'debit_cents' => $debit, 'credit_cents' => $credit],
    );
}

function obSync(): OpeningBalanceJournalSynchronizer
{
    return app(OpeningBalanceJournalSynchronizer::class);
}

it('creates one balanced posted entry with an OBE plug', function () {
    obTarget($this->state, '1000', debit: 100000);   // Chequing
    obTarget($this->state, '1300', debit: 50000);    // Prepaid Expenses
    obTarget($this->state, '2700', credit: 30000);   // Bank Loan

    obTarget($this->state, '3000', credit: 120000);
    $entry = obSync()->finalize($this->state->refresh());

    expect($entry)->not->toBeNull();
    expect($entry->isPosted())->toBeTrue();
    expect($entry->entry_date->toDateString())->toBe('2026-06-30');
    expect($entry->isBalanced())->toBeTrue();

    $obe = obAccount('3000');
    expect($entry->lines->firstWhere('account_id', obAccount('1000')->id)->debit_cents)->toBe(100000);
    expect($entry->lines->firstWhere('account_id', obAccount('1300')->id)->debit_cents)->toBe(50000);
    expect($entry->lines->firstWhere('account_id', obAccount('2700')->id)->credit_cents)->toBe(30000);
    expect($entry->lines->firstWhere('account_id', $obe->id)->credit_cents)->toBe(120000);

    expect($this->state->refresh()->journal_entry_id)->toBe($entry->id);
    expect($this->state->apply_error)->toBeNull();
});

it('previews multiple draft edits without touching the ledger, then seals one journal', function () {
    obTarget($this->state, '1000', debit: 100000);
    expect(fn () => obSync()->finalize($this->state))->toThrow(RuntimeException::class, 'equal debits');
    obTarget($this->state, '1000', debit: 80000);
    obTarget($this->state, '2700', credit: 80000);
    $plan = app(OpeningBalanceStatusBuilder::class)->build($this->state->fresh());
    expect($plan['errors'])->toBeEmpty()
        ->and($plan['rows'][0]['projected'])->toBe(80000)
        ->and($plan['rows'][0]['actual'])->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and((int) obAccount('1000')->balance_cents)->toBe(0)
        ->and($this->company->fresh()->lock_date)->toBeNull();

    $entry = obSync()->finalize($this->state);
    $snapshot = AccountingAuditRecorder::snapshotJournalEntry($entry);
    $auditCount = AccountingAuditLog::withoutGlobalScopes()->count();
    expect($entry->totalDebitsCents())->toBe(80000);
    expect(fn () => obSync()->finalize($this->state))->toThrow(RuntimeException::class, 'finalized');
    expect(fn () => $this->state->update(['as_of_date' => '2026-07-31']))->toThrow(RuntimeException::class, 'finalized');
    expect(fn () => $this->state->withDraft(fn ($draft) => $draft->rows()->delete()))->toThrow(RuntimeException::class, 'finalized');
    expect(AccountingAuditRecorder::snapshotJournalEntry($entry->fresh()))->toBe($snapshot)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($this->state->rows()->count())->toBe(2)
        ->and(AccountingAuditLog::withoutGlobalScopes()->count())->toBe($auditCount)
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-06-30');
});

it('nets against pre-existing opening entries instead of double-counting', function () {
    // The scattered accounts-page mechanism already posted $200 to Prepaid.
    app(PostAccountOpeningBalance::class)->handle(obAccount('1300'), 20000, '2026-06-30');

    obTarget($this->state, '1300', debit: 50000);
    obTarget($this->state, '3000', credit: 50000);
    $entry = obSync()->finalize($this->state->refresh());

    // Maintained line is only the difference…
    expect($entry->lines->firstWhere('account_id', obAccount('1300')->id)->debit_cents)->toBe(30000);

    // …so the reported as-of balance lands exactly on the target.
    $report = app(ReportCalculator::class)->trialBalance($this->company, CarbonImmutable::parse('2026-06-30'));
    $prepaid = $report->firstWhere(fn ($row) => $row['account']->code === '1300');
    expect($prepaid['balance'])->toBe(50000);
});

it('rejects unexplained control accounts even when trial balance totals match', function () {
    obTarget($this->state, '1100', debit: 55500);
    obTarget($this->state, '2000', credit: 44400);
    obTarget($this->state, '1400', debit: 12300);
    obTarget($this->state, '2700', credit: 23400);
    $plan = app(OpeningBalanceStatusBuilder::class)->build($this->state);
    expect(array_keys($plan['lines']))->toBe([obAccount('2700')->id]);
    expect(fn () => obSync()->finalize($this->state))->toThrow(RuntimeException::class, 'Reconcile');
    expect(JournalEntry::query()->count())->toBe(0)->and($this->company->fresh()->lock_date)->toBeNull();
});

it('rejects a later existing period lock without moving it or losing the draft', function () {
    $this->company->update(['lock_date' => '2026-12-31']);
    obTarget($this->state, '1000', debit: 100000);
    obTarget($this->state, '2700', credit: 100000);
    expect(fn () => obSync()->finalize($this->state))->toThrow(PeriodLockedException::class);
    expect($this->state->fresh()->journal_entry_id)->toBeNull()
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-12-31')
        ->and($this->state->rows()->count())->toBe(2);
    $this->company->update(['lock_date' => null]);
    $this->state->update(['as_of_date' => '2026-07-31']);
    $entry = obSync()->finalize($this->state);
    expect($entry->entry_date->toDateString())->toBe('2026-07-31')
        ->and($entry->lines()->first()->entry_date->toDateString())->toBe('2026-07-31');
});

it('displays a mismatched legacy journal baseline without posting, reversing or clearing it', function () {
    $entry = app(PostAccountOpeningBalance::class)->handle(obAccount('1300'), 20000, '2026-06-30');
    obTarget($this->state, '1300', debit: 50000);
    obTarget($this->state, '3000', credit: 50000);
    $this->state->update(['journal_entry_id' => $entry->id]);
    $before = AccountingAuditRecorder::snapshotJournalEntry($entry->fresh());
    $plan = app(OpeningBalanceStatusBuilder::class)->build($this->state->fresh());
    expect($plan['rows'][0]['actual'])->toBe(20000)
        ->and($plan['rows'][0]['variance'])->toBe(30000)
        ->and($plan['lines'])->toBeEmpty();
    expect(fn () => obSync()->finalize($this->state))->toThrow(RuntimeException::class, 'read-only');
    expect(AccountingAuditRecorder::snapshotJournalEntry($entry->fresh()))->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and((int) obAccount('1300')->balance_cents)->toBe(20000);
});

it('stamps bank and credit-card lines cleared, leaving the plug untouched', function () {
    obTarget($this->state, '1000', debit: 100000);  // Bank
    obTarget($this->state, '2100', credit: 20000);  // Credit Card
    obTarget($this->state, '1300', debit: 5000);    // Current asset

    obTarget($this->state, '3000', credit: 85000);
    $entry = obSync()->finalize($this->state->refresh());

    $bankLine = $entry->lines()->where('account_id', obAccount('1000')->id)->first();
    $cardLine = $entry->lines()->where('account_id', obAccount('2100')->id)->first();
    $prepaidLine = $entry->lines()->where('account_id', obAccount('1300')->id)->first();
    $obeLine = $entry->lines()->where('account_id', obAccount('3000')->id)->first();

    expect($bankLine->cleared_at)->not->toBeNull();
    expect($bankLine->bank_reconciliation_id)->toBeNull();
    expect($cardLine->cleared_at)->not->toBeNull();
    expect($prepaidLine->cleared_at)->toBeNull();
    expect($obeLine->cleared_at)->toBeNull();
});

it('keeps the audit chain intact through finalization', function () {
    obTarget($this->state, '1000', debit: 90000);
    obTarget($this->state, '2700', credit: 90000);
    obSync()->finalize($this->state);

    $rows = AccountingAuditLog::withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->orderBy('sequence')
        ->get();

    expect($rows)->not->toBeEmpty();

    $previous = str_repeat('0', 64);

    foreach ($rows as $row) {
        expect($row->previous_hash)->toBe($previous);
        expect($row->row_hash)->toBe(
            AccountingAuditRecorder::hashFromInput($row->previous_hash, $row->hash_input),
        );
        $previous = $row->row_hash;
    }
});

it('folds draft targets together when their accounts are merged', function () {
    obTarget($this->state, '6000', debit: 50000);   // Advertising (survivor)
    obTarget($this->state, '6010', debit: 20000);   // Bank Charges (loser)

    $survivor = obAccount('6000');
    $loser = obAccount('6010');

    app(MergeAccounts::class)->handle($loser, $survivor);

    $rows = $this->state->rows()->get();
    expect($rows)->toHaveCount(1);
    expect((int) $rows->first()->account_id)->toBe($survivor->id);
    expect((int) $rows->first()->debit_cents)->toBe(70000);

    // A loser-only target simply repoints.
    obTarget($this->state, '1010', debit: 5000);    // Savings
    app(MergeAccounts::class)->handle(obAccount('1010'), obAccount('1000'));

    expect((int) $this->state->rows()->where('account_id', obAccount('1000')->id)->first()->debit_cents)->toBe(5000);
});

it('refuses to post from a legacy finalized state', function () {
    obTarget($this->state, '1000', debit: 100000);
    $this->state->update(['status' => OpeningBalanceState::STATUS_FINALIZED]);

    expect(fn () => obSync()->finalize($this->state->refresh()))
        ->toThrow(RuntimeException::class);
});
