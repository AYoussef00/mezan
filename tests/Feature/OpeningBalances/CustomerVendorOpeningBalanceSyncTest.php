<?php

use App\Actions\Sales\PostCustomerOpeningBalance;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Models\VendorCredit;
use App\Services\OpeningBalances\CustomerOpeningBalanceSync;
use App\Services\OpeningBalances\OpeningBalanceJournalSynchronizer;
use App\Services\OpeningBalances\VendorOpeningBalanceSync;
use App\Services\Reporting\OpenDocumentAgingBuilder;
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

function arSync(): CustomerOpeningBalanceSync
{
    return app(CustomerOpeningBalanceSync::class);
}

function apSync(): VendorOpeningBalanceSync
{
    return app(VendorOpeningBalanceSync::class);
}

function finalizeContactDraft(OpeningBalanceState $state, string $code, int $signed): void
{
    foreach ([$code => $signed, '3000' => -$signed] as $account => $amount) {
        $state->rows()->create([
            'company_id' => $state->company_id, 'account_id' => Account::query()->where('code', $account)->firstOrFail()->id,
            'debit_cents' => max(0, $amount), 'credit_cents' => max(0, -$amount),
        ]);
    }
    app(OpeningBalanceJournalSynchronizer::class)->finalize($state);
}

it('edits, flips and zeroes customer drafts without creating or voiding documents', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);
    foreach ([125000, 110000, -20000, 0] as $amount) {
        arSync()->set($this->state, $customer, $amount);
        expect(arSync()->currentFor($customer)['net'])->toBe($amount)
            ->and((int) $customer->fresh()->ar_balance_cents)->toBe(0);
    }
    expect($this->state->details()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(0)->and(CreditMemo::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('ties the AR aging grand total to the control account with no unattributed row', function () {
    $alice = Contact::factory()->customer()->create(['company_id' => $this->company->id, 'display_name' => 'Alice Ltd']);
    $bob = Contact::factory()->customer()->create(['company_id' => $this->company->id, 'display_name' => 'Bob Inc']);

    arSync()->set($this->state, $alice, 100000);
    arSync()->set($this->state, $bob, -25000);

    finalizeContactDraft($this->state, '1100', 75000);
    $asOf = CarbonImmutable::parse('2026-06-30');
    $summary = app(OpenDocumentAgingBuilder::class)->summary($this->company, 'ar', $asOf, false);

    expect($summary['totals']['total'])->toBe(75000);

    $arAccount = Account::query()->where('code', '1100')->firstOrFail();
    expect(app(ReportCalculator::class)->balanceAsOf($arAccount, $asOf))->toBe(75000);

    $names = array_column($summary['rows'], 'name');
    expect($names)->toContain('Alice Ltd');
    expect(implode('|', $names))->not->toContain('no customer');
});

it('edits, flips and zeroes AP before finalizing one vendor credit', function () {
    $vendor = Contact::factory()->vendor()->create(['company_id' => $this->company->id]);
    foreach ([80000, 60000, 0, -10000] as $amount) {
        apSync()->set($this->state, $vendor, $amount);
        expect(apSync()->currentFor($vendor)['net'])->toBe($amount);
    }
    expect(Bill::query()->count())->toBe(0)->and(VendorCredit::query()->count())->toBe(0)
        ->and((int) $vendor->fresh()->ap_balance_cents)->toBe(0);
    finalizeContactDraft($this->state, '2000', 10000);
    $credit = VendorCredit::query()->sole();
    expect(fn () => apSync()->set($this->state, $vendor, 0))->toThrow(RuntimeException::class, 'finalized');
    expect($credit->fresh()->getAttributes())->toBe($credit->getAttributes())
        ->and($credit->total_cents)->toBe(10000)->and($vendor->fresh()->ap_balance_cents)->toBe(-10000);
});

it('ties the AP aging grand total to the control account', function () {
    $vendor = Contact::factory()->vendor()->create(['company_id' => $this->company->id]);

    apSync()->set($this->state, $vendor, 43210);
    finalizeContactDraft($this->state, '2000', -43210);

    $asOf = CarbonImmutable::parse('2026-06-30');
    $summary = app(OpenDocumentAgingBuilder::class)->summary($this->company, 'ap', $asOf, false);

    expect($summary['totals']['total'])->toBe(43210);

    $apAccount = Account::query()->where('code', '2000')->firstOrFail();
    expect(app(ReportCalculator::class)->balanceAsOf($apAccount, $asOf))->toBe(43210);
});

it('preserves legacy opening invoices, payments and source journals instead of consolidating', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);
    $action = app(PostCustomerOpeningBalance::class);
    $first = $action->handle($customer, 40000, $this->state->asOf());
    $action->handle($customer, 10000, $this->state->asOf());
    Invoice::query()->whereKey($first)->update(['amount_paid_cents' => 5000]);
    $before = Invoice::query()->with('lines', 'journalEntry.lines')->orderBy('id')->get()->toArray();
    expect(arSync()->currentFor($customer)['net'])->toBe(50000);
    foreach ([45000, -5000, 0] as $amount) {
        expect(fn () => arSync()->set($this->state, $customer, $amount))->toThrow(RuntimeException::class, 'read-only');
    }
    expect(fn () => arSync()->renameDocument($customer, 'RENAME'))->toThrow(RuntimeException::class, 'read-only');
    expect(fn () => app(OpeningBalanceJournalSynchronizer::class)->finalize($this->state))->toThrow(RuntimeException::class, 'read-only');
    expect(Invoice::query()->with('lines', 'journalEntry.lines')->orderBy('id')->get()->toArray())->toBe($before)
        ->and($customer->fresh()->ar_balance_cents)->toBe(50000)
        ->and(JournalEntry::query()->count())->toBe(2);
});

it('names the opening invoice with the number the operator supplies', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);

    arSync()->set($this->state, $customer, 125000, 'INV 27/10020');

    finalizeContactDraft($this->state, '1100', 125000);
    $invoice = Invoice::query()->where('contact_id', $customer->id)->firstOrFail();
    expect($invoice->invoice_no)->toBe('INV 27/10020');
    expect($invoice->journalEntry->memo)->toContain('INV 27/10020');
});

it('renames only the draft and protects the final reference and journal memo', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);
    arSync()->set($this->state, $customer, 125000);
    expect(arSync()->renameDocument($customer, 'INV 27/10020'))->toBeTrue();
    expect(Invoice::query()->count())->toBe(0);
    finalizeContactDraft($this->state, '1100', 125000);
    $invoice = Invoice::query()->sole();
    expect(fn () => arSync()->renameDocument($customer, 'NEW'))->toThrow(RuntimeException::class, 'finalized');
    expect($invoice->fresh()->invoice_no)->toBe('INV 27/10020')
        ->and($invoice->journalEntry->memo)->toContain('INV 27/10020')
        ->and(arSync()->documentNumberFor($customer))->toBe('INV 27/10020');
});

it('reports the number back through documentNumberFor for a credit memo', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);

    arSync()->set($this->state, $customer, -2550, 'CM-2027-004');

    expect(arSync()->documentNumberFor($customer))->toBe('CM-2027-004');
    finalizeContactDraft($this->state, '1100', -2550);
    expect(CreditMemo::query()->where('contact_id', $customer->id)->value('credit_memo_no'))->toBe('CM-2027-004');
});

it('refuses a document number another document already owns', function () {
    $first = Contact::factory()->customer()->create(['company_id' => $this->company->id]);
    $second = Contact::factory()->customer()->create(['company_id' => $this->company->id]);

    arSync()->set($this->state, $first, 10000, 'INV 27/10020');

    expect(fn () => arSync()->set($this->state, $second, 20000, 'INV 27/10020'))
        ->toThrow(RuntimeException::class, 'already in use');

    // …and a rename onto a taken number is refused just as loudly.
    arSync()->set($this->state, $second, 20000, 'INV 27/10021');

    expect(fn () => arSync()->renameDocument($second, 'INV 27/10020'))
        ->toThrow(RuntimeException::class, 'already in use');

    expect(arSync()->documentNumberFor($second))->toBe('INV 27/10021');
});

it('keeps the supplied number when the balance is edited afterwards', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);

    arSync()->set($this->state, $customer, 125000, 'INV 27/10020');
    arSync()->set($this->state, $customer, 110000, 'INV 27/10020');

    finalizeContactDraft($this->state, '1100', 110000);
    $invoice = Invoice::query()->where('contact_id', $customer->id)->firstOrFail();
    expect($invoice->invoice_no)->toBe('INV 27/10020');
    expect((int) $invoice->total_cents)->toBe(110000);
});

it('renames a vendor opening bill and honours a supplied bill number', function () {
    $vendor = Contact::factory()->vendor()->create(['company_id' => $this->company->id]);

    apSync()->set($this->state, $vendor, 42500, 'BILL-88213');

    expect(Bill::query()->count())->toBe(0);
    expect(apSync()->documentNumberFor($vendor))->toBe('BILL-88213');
    expect(apSync()->renameDocument($vendor, 'BILL-88999'))->toBeTrue();
    finalizeContactDraft($this->state, '2000', -42500);
    $bill = Bill::query()->sole();
    expect(fn () => apSync()->renameDocument($vendor, 'NEW'))->toThrow(RuntimeException::class, 'finalized');
    expect($bill->fresh()->bill_no)->toBe('BILL-88999');
    expect($bill->fresh()->journalEntry->memo)->toContain('BILL-88999');
});

it('holds off renaming when the customer has no opening document yet', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);

    expect(arSync()->renameDocument($customer, 'INV 27/10020'))->toBeFalse();
    expect(arSync()->documentNumberFor($customer))->toBeNull();
});

it('rejects a document number longer than the column allows', function () {
    $customer = Contact::factory()->customer()->create(['company_id' => $this->company->id]);

    expect(fn () => arSync()->set($this->state, $customer, 10000, str_repeat('X', 41)))
        ->toThrow(RuntimeException::class, 'too long');
});
