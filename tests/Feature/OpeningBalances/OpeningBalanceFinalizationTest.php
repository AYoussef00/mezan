<?php

use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Services\OpeningBalances\CustomerOpeningBalanceSync;
use App\Services\OpeningBalances\Importers\DepositsInTransitCsvImporter;
use App\Services\OpeningBalances\Importers\OpeningCustomerBalancesCsvImporter;
use App\Services\OpeningBalances\Importers\OpeningTrialBalanceCsvImporter;
use App\Services\OpeningBalances\Importers\OpeningVendorBalancesCsvImporter;
use App\Services\OpeningBalances\Importers\OutstandingChequesCsvImporter;
use App\Services\OpeningBalances\OpeningBalanceJournalSynchronizer;
use App\Services\OpeningBalances\OpeningBalanceStatusBuilder;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Reporting\ReportCalculator;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->state = OpeningBalanceState::create(['company_id' => $this->company->id, 'as_of_date' => '2026-06-30']);
    $this->customer = Contact::factory()->customer()->create(['display_name' => 'Alice']);
    $this->vendor = Contact::factory()->vendor()->create(['display_name' => 'Bob']);
    $this->bank = Account::query()->where('code', '1000')->firstOrFail();
    $this->files = [
        OpeningTrialBalanceCsvImporter::class => "account_code,debit,credit\n1000,1000,\n1100,200,\n2000,,150\n3100,,1050\n",
        OpeningCustomerBalancesCsvImporter::class => "customer_display_name,balance,document_no\nAlice,200,INV-42\n",
        OpeningVendorBalancesCsvImporter::class => "vendor_display_name,balance,document_no\nBob,150,BILL-11\n",
        OutstandingChequesCsvImporter::class => "bank_account_code,cheque_no,cheque_date,payee_name,amount,memo\n1000,987,2026-06-15,Acme,120,Test\n",
        DepositsInTransitCsvImporter::class => "bank_account_code,deposit_date,description,amount,memo\n1000,2026-06-23,Sales,50,Test\n",
    ];
    foreach ($this->files as $class => $contents) {
        $file = UploadedFile::fake()->createWithContent('opening.csv', $contents);
        expect(app($class)->commitForCompany($file->getRealPath(), $this->company)->errors)->toBeEmpty();
    }
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('stages all five imports and posts the complete set exactly once', function () {
    $preview = app(OpeningBalanceStatusBuilder::class)->build($this->state->fresh());
    $reports = app(ReportCalculator::class);
    expect($preview['errors'])->toBeEmpty()
        ->and($preview['ar']['projected'])->toBe(20000)
        ->and($preview['ap']['projected'])->toBe(-15000)
        ->and($preview['banks'][0]['statement_side'])->toBe(107000)
        ->and($reports->balanceAsOf($this->bank, $this->state->asOf()))->toBe(0)
        ->and($this->state->details()->count())->toBe(4)
        ->and(JournalEntry::query()->count())->toBe(0);
    foreach ([Invoice::class, Bill::class, Cheque::class, Deposit::class] as $model) {
        expect($model::query()->count())->toBe(0);
    }

    $service = app(OpeningBalanceJournalSynchronizer::class);
    $entry = $service->finalize($this->state);
    expect($entry->lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(107000)
        ->and($reports->balanceAsOf($this->bank->fresh(), $this->state->asOf()))->toBe(100000)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(20000)
        ->and($this->vendor->fresh()->ap_balance_cents)->toBe(15000)
        ->and($this->state->details()->count())->toBe(0);
    $posted = JournalEntry::query()->with('lines')->orderBy('id')->get()->toArray();
    expect($posted)->toHaveCount(5);
    expect(fn () => $service->finalize($this->state))->toThrow(RuntimeException::class, 'finalized');
    foreach ($this->files as $class => $contents) {
        $file = UploadedFile::fake()->createWithContent('opening.csv', $contents);
        expect(app($class)->commitForCompany($file->getRealPath(), $this->company)->errors[0]['message'])->toContain('finalized');
    }
    expect(JournalEntry::query()->with('lines')->orderBy('id')->get()->toArray())->toBe($posted);
});

it('rolls back earlier postings, audit and caches and retains all drafts on a late failure', function () {
    $audit = AccountingAuditLog::withoutGlobalScopes()->count();
    $this->mock(DepositPoster::class)->shouldReceive('post')->once()->andReturnUsing(function () {
        expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(3);
        throw new RuntimeException('Simulated deposit failure');
    });
    expect(fn () => app(OpeningBalanceJournalSynchronizer::class)->finalize($this->state))
        ->toThrow(RuntimeException::class, 'Simulated deposit failure');
    expect($this->state->fresh()->isFinalized())->toBeFalse()
        ->and($this->state->details()->count())->toBe(4)
        ->and($this->company->fresh()->lock_date)->toBeNull()
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(0)
        ->and((int) $this->customer->fresh()->ar_balance_cents)->toBe(0)
        ->and((int) $this->vendor->fresh()->ap_balance_cents)->toBe(0)
        ->and(AccountingAuditLog::withoutGlobalScopes()->count())->toBe($audit);
    foreach ([Invoice::class, Bill::class, Cheque::class, Deposit::class, JournalEntry::class] as $model) {
        expect($model::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
    }
});

it('preflights the entire set again before the first posting', function () {
    $this->state->update(['as_of_date' => '2026-06-20']);
    $this->mock(InvoicePoster::class)->shouldNotReceive('post');
    expect(fn () => app(OpeningBalanceJournalSynchronizer::class)->finalize($this->state))
        ->toThrow(RuntimeException::class, 'conversion date');
    expect(JournalEntry::query()->count())->toBe(0)->and($this->state->details()->count())->toBe(4);
});

it('rejects a different tenant even when handed a valid workspace instance', function () {
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    expect(fn () => app(CustomerOpeningBalanceSync::class)->set($this->state, $this->customer, 0))
        ->toThrow(RuntimeException::class, 'different company');
    expect(fn () => app(OpeningBalanceJournalSynchronizer::class)->finalize($this->state))
        ->toThrow(RuntimeException::class, 'different company');
    expect($this->state->details()->withoutGlobalScopes()->count())->toBe(4);
});
