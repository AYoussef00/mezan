<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\ReverseJournalEntry;
use App\Actions\Accounting\SaveAccount;
use App\Enums\AccountSubtype;
use App\Enums\ChequeStatus;
use App\Enums\Country;
use App\Enums\TaxReturnStatus;
use App\Enums\TransferStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\Transfer;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\TransferPoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    app()->instance('current_company', $this->company);

    $this->bank = Account::where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->poster = app(JournalPoster::class);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function coreClosureDraft(Account $bank): JournalEntry
{
    $income = Account::where('subtype', AccountSubtype::Income->value)->firstOrFail();
    $draft = JournalEntry::create(['entry_no' => 'JE-000001', 'entry_date' => '2026-03-15']);
    $draft->lines()->createMany([
        ['account_id' => $bank->id, 'debit_cents' => 12500, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 12500, 'line_order' => 1],
    ]);

    return $draft;
}

it('voids the saved amounts once in the open period and preserves the closed financial reports', function () {
    $original = $this->poster->post(coreClosureDraft($this->bank));
    $retry = $original->fresh(['lines', 'company']);
    $original->load('company');
    $closed = CarbonImmutable::parse('2026-03-31');
    $open = CarbonImmutable::parse('2026-04-01');
    $this->company->update(['lock_date' => $closed->toDateString()]);

    expect(fn () => $this->poster->void($original, $closed))->toThrow(PeriodLockedException::class);
    expect($original->fresh()->isVoided())->toBeFalse()
        ->and(JournalEntry::where('reverses_entry_id', $original->id)->count())->toBe(0);

    // A balanced but stale relation must not determine the reversal amounts.
    $original->lines[0]->debit_cents = 500;
    $original->lines[1]->credit_cents = 500;
    $reversal = $this->poster->void($original, $open);
    expect(fn () => $this->poster->void($retry, $open))->toThrow(PostingValidationException::class);

    $reports = app(ReportCalculator::class);
    $ledger = $reports->generalLedger($this->bank, $open, $open->endOfMonth());
    expect($original->fresh()->reversed_by_entry_id)->toBe($reversal->id)
        ->and(JournalEntry::where('reverses_entry_id', $original->id)->count())->toBe(1)
        ->and($this->bank->fresh()->balance_cents)->toBe(0)
        ->and($ledger['opening'])->toBe(12500)
        ->and($ledger['lines']->pluck('credit')->all())->toBe([12500])
        ->and($ledger['closing'])->toBe(0)
        ->and($reports->netIncomeYtd($this->company, $closed))->toBe(12500)
        ->and($reports->netIncomeYtd($this->company, $open))->toBe(0)
        ->and($reports->trialBalance($this->company, $open))->toBeEmpty();
});

it('allows only one posted accrual reversal and refuses a competing void', function () {
    $original = $this->poster->post(coreClosureDraft($this->bank));
    $date = CarbonImmutable::parse('2026-04-01');
    $action = app(ReverseJournalEntry::class);
    $first = $action->handle($original, $date);
    $second = $action->handle($original, $date);

    $this->poster->post($first);
    expect(fn () => $this->poster->post($second))->toThrow(PostingValidationException::class);
    expect(fn () => $this->poster->void($original, $date))->toThrow(PostingValidationException::class);
    expect($original->fresh()->reversed_by_entry_id)->toBe($first->id)
        ->and($original->fresh()->isVoided())->toBeFalse()
        ->and($second->fresh()->isPosted())->toBeFalse()
        ->and($second->lines()->where('is_posted', true)->exists())->toBeFalse()
        ->and($this->bank->fresh()->balance_cents)->toBe(0);
});

it('rejects a pending accrual reversal after the original was voided', function () {
    $original = $this->poster->post(coreClosureDraft($this->bank));
    $date = CarbonImmutable::parse('2026-04-01');
    $pending = app(ReverseJournalEntry::class)->handle($original, $date);
    $void = $this->poster->void($original, $date);

    expect(fn () => $this->poster->post($pending))->toThrow(PostingValidationException::class);
    expect($pending->fresh()->isPosted())->toBeFalse()
        ->and($original->fresh()->reversed_by_entry_id)->toBe($void->id)
        ->and($this->bank->fresh()->balance_cents)->toBe(0);
});

it('cannot post a reversal of an unposted original', function () {
    $draft = coreClosureDraft($this->bank);
    $reversal = app(ReverseJournalEntry::class)->handle($draft, CarbonImmutable::parse('2026-04-01'));

    expect(fn () => $this->poster->post($reversal))->toThrow(PostingValidationException::class);
    expect($draft->fresh()->reversed_by_entry_id)->toBeNull()
        ->and(JournalEntry::where('is_posted', true)->exists())->toBeFalse();
});

it('never books a same-currency transfer discrepancy to exchange gain or loss', function (bool $foreign) {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    $newBank = fn (string $code) => app(SaveAccount::class)->handle([
        'code' => $code, 'name' => 'Bank '.$code, 'subtype' => AccountSubtype::Bank->value,
        'currency_code' => $foreign ? 'USD' : 'CAD',
    ]);
    $from = $foreign ? $newBank('1015') : $this->bank;
    $to = $newBank('1011');
    $transfer = Transfer::create([
        'from_account_id' => $from->id, 'to_account_id' => $to->id,
        'transfer_no' => 'XFR-MISMATCH', 'transfer_date' => '2026-03-15',
        'from_amount_cents' => 10000, 'to_amount_cents' => $foreign ? 10000 : 9900,
        'from_fx_rate' => $foreign ? '1.35' : null, 'to_fx_rate' => $foreign ? '1.34' : null,
    ]);

    expect(fn () => app(TransferPoster::class)->post($transfer))->toThrow(PostingValidationException::class);
    expect($transfer->fresh()->status)->toBe(TransferStatus::Draft)
        ->and($transfer->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::where('source_type', Transfer::class)->exists())->toBeFalse()
        ->and(Account::findOrFail($this->company->exchange_gain_loss_account_id)->balance_cents)->toBe(0);
})->with(['unequal CAD amounts' => [false], 'conflicting USD rates' => [true]]);

it('rejects a cheque when only its secondary tax agency has filed', function () {
    $gst = TaxCode::where('code', 'GST')->firstOrFail();
    $qst = TaxCode::where('code', 'QST-QC')->firstOrFail();
    TaxReturn::create([
        'tax_agency_id' => $qst->agency_id, 'tax_return_no' => 'TR-QST',
        'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        'status' => TaxReturnStatus::Filed, 'filed_at' => now(),
    ]);
    $cheque = Cheque::create([
        'bank_account_id' => $this->bank->id, 'cheque_no' => '1001',
        'cheque_date' => '2026-03-31', 'payee_name' => 'Supplies',
    ]);
    $cheque->lines()->create([
        'account_id' => Account::where('subtype', AccountSubtype::Expense->value)->firstOrFail()->id,
        'description' => 'Supplies', 'amount_cents' => 10000,
        'tax_code_id' => $gst->id, 'tax_cents' => 500,
        'secondary_tax_code_id' => $qst->id, 'secondary_tax_cents' => 998,
    ]);

    expect(fn () => app(ChequePoster::class)->post($cheque))->toThrow(TaxPeriodFiledException::class);
    expect($cheque->fresh()->status)->toBe(ChequeStatus::Draft)
        ->and($cheque->fresh()->journal_entry_id)->toBeNull()
        ->and($this->bank->fresh()->balance_cents)->toBe(0);
});
