<?php

use App\Actions\Accounting\CloseAccountingPeriod;
use App\Actions\Accounting\CloseFiscalYear;
use App\Actions\Accounting\ReopenFiscalYear;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2027-01-15 12:00:00');

    $this->owner = User::factory()->create();
    $this->company = Company::factory()->create(['fiscal_year_start_month' => 1, 'timezone' => 'UTC']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->owner);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function closeBooksAccounts(Company $company): array
{
    return [
        'bank' => Account::query()->where('subtype', AccountSubtype::Bank->value)->first(),
        'income' => Account::query()->where('subtype', AccountSubtype::Income->value)->first(),
        'expense' => Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first(),
        'retained' => Account::query()->where('subtype', AccountSubtype::RetainedEarnings->value)->first(),
    ];
}

function postCloseBooksEntry(Company $company, string $date, Account $debit, Account $credit, int $cents, string $number): JournalEntry
{
    $entry = JournalEntry::create([
        'company_id' => $company->id,
        'entry_no' => $number,
        'entry_date' => $date,
        'memo' => $number,
    ]);

    $entry->lines()->createMany([
        ['account_id' => $debit->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => $credit->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1],
    ]);

    return app(JournalPoster::class)->post($entry->fresh(['lines']));
}

function seedClosedYearActivity(): array
{
    $accounts = closeBooksAccounts(test()->company);
    postCloseBooksEntry(test()->company, '2026-03-01', $accounts['bank'], $accounts['income'], 100000, 'JE-SALE');
    postCloseBooksEntry(test()->company, '2026-04-01', $accounts['expense'], $accounts['bank'], 30000, 'JE-EXP');

    return $accounts;
}

function closePeriodsThrough(string $throughMonth): void
{
    $first = JournalEntry::query()->where('is_posted', true)->min('entry_date');
    $cursor = CarbonImmutable::parse($first)->startOfMonth();
    $last = CarbonImmutable::parse($throughMonth)->startOfMonth();

    while ($cursor->lessThanOrEqualTo($last)) {
        $alreadyClosed = \App\Models\AccountingPeriodClose::query()
            ->whereDate('period_start', $cursor->toDateString())
            ->whereNull('reopened_at')
            ->whereNotNull('closed_at')
            ->exists();

        if (! $alreadyClosed) {
            app(CloseAccountingPeriod::class)->handle(
                test()->company->fresh(),
                test()->owner,
                $cursor->toDateString(),
                'password',
            );
        }

        $cursor = $cursor->addMonth();
    }
}

function balanceSheetEquity(Company $company, CarbonImmutable $asOf): int
{
    $calc = app(ReportCalculator::class);
    $accounts = Account::withoutGlobalScopes()
        ->where('company_id', $company->id)
        ->where('type', AccountType::Equity->value)
        ->get();

    $equity = $accounts->sum(fn (Account $account) => $calc->balanceAsOf($account, $asOf));

    return $equity + $calc->priorRetainedEarnings($company, $asOf) + $calc->netIncomeYtd($company, $asOf);
}

it('leaves unclosed books on the report-side retained earnings rollforward', function () {
    seedClosedYearActivity();
    $calc = app(ReportCalculator::class);
    $asOf = CarbonImmutable::parse('2027-01-15');

    expect($calc->priorRetainedEarnings($this->company, $asOf))->toBe(70000)
        ->and($calc->netIncomeYtd($this->company, $asOf))->toBe(0)
        ->and(balanceSheetEquity($this->company, $asOf))->toBe(70000);

    $income = closeBooksAccounts($this->company)['income'];
    $trial = $calc->trialBalance($this->company, CarbonImmutable::parse('2026-12-31'));
    $incomeRow = $trial->first(fn ($row) => $row['account']->id === $income->id);

    expect($incomeRow['balance'])->toBe(100000);
});

it('closes a completed year, keeps the income statement, and ties the balance sheet', function () {
    $accounts = seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');
    $calc = app(ReportCalculator::class);
    $yearEnd = CarbonImmutable::parse('2026-12-31');
    $beforeEquity = balanceSheetEquity($this->company, $yearEnd);

    $close = app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password');

    expect($close->isClosed())->toBeTrue()
        ->and($close->journal_entry_id)->not->toBeNull()
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-12-31')
        ->and($this->company->fresh()->lockMode())->toBe(PeriodLockMode::Block);

    $journal = $close->journalEntry()->withoutGlobalScopes()->first();
    expect($journal->source_type)->toBe(FiscalYearClose::class)
        ->and($journal->entry_date->toDateString())->toBe('2026-12-31')
        ->and($journal->lines->every(fn ($line) => $line->class_id === null && $line->location_id === null && $line->fund_id === null))->toBeTrue();

    expect($calc->reportingBalanceAsOf($this->company, $accounts['income']->fresh(), $yearEnd))->toBe(0)
        ->and($calc->reportingBalanceAsOf($this->company, $accounts['expense']->fresh(), $yearEnd))->toBe(0)
        ->and($calc->balanceAsOf($accounts['retained']->fresh(), $yearEnd))->toBe(70000)
        ->and($calc->netIncomeYtd($this->company, $yearEnd))->toBe(0)
        ->and($calc->priorRetainedEarnings($this->company, CarbonImmutable::parse('2027-01-15')))->toBe(0)
        ->and(balanceSheetEquity($this->company, $yearEnd))->toBe($beforeEquity)
        ->and($calc->periodChange($accounts['income']->fresh(), CarbonImmutable::parse('2026-01-01'), $yearEnd, excludeClosing: true))->toBe(100000)
        ->and($calc->periodChange($accounts['expense']->fresh(), CarbonImmutable::parse('2026-01-01'), $yearEnd, excludeClosing: true))->toBe(30000);

    $cashFlow = $calc->cashFlow($this->company, CarbonImmutable::parse('2026-01-01'), $yearEnd);
    expect($cashFlow['net_income'])->toBe(70000)
        ->and($cashFlow['reconciles'])->toBeTrue();

    $nextStart = CarbonImmutable::parse('2027-01-01');
    expect($calc->periodChange($accounts['income']->fresh(), $nextStart, CarbonImmutable::parse('2027-01-15'), excludeClosing: true))->toBe(0);

    expect(fn () => app(CloseFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password'))
        ->toThrow(ValidationException::class);

    expect(fn () => postCloseBooksEntry($this->company->fresh(), '2026-06-01', $accounts['bank'], $accounts['income'], 1000, 'JE-LATE'))
        ->toThrow(PeriodLockedException::class);

    $log = AccountingAuditLog::withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->where('action', AuditAction::FiscalYearClosed->value)
        ->first();
    expect($log)->not->toBeNull();
});

it('does not move a later lock backward when closing', function () {
    seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');
    $this->company->update(['lock_date' => '2027-01-10', 'lock_mode' => PeriodLockMode::Warn]);

    app(CloseFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');

    expect($this->company->fresh()->lock_date->toDateString())->toBe('2027-01-10')
        ->and($this->company->fresh()->lockMode())->toBe(PeriodLockMode::Block);
});

it('reopens a closed year and allows closing it again', function () {
    $accounts = seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');
    app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password');

    $reopened = app(ReopenFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');

    expect($reopened->isClosed())->toBeFalse()
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-12-31')
        ->and($accounts['retained']->fresh()->balance_cents)->toBe(0)
        ->and(app(ReportCalculator::class)->reportingBalanceAsOf($this->company, $accounts['income']->fresh(), CarbonImmutable::parse('2026-12-31')))->toBe(100000);

    $closedAgain = app(CloseFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');
    expect($closedAgain->isClosed())->toBeTrue();

    $log = AccountingAuditLog::withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->where('action', AuditAction::FiscalYearReopened->value)
        ->first();
    expect($log)->not->toBeNull();
});

it('refuses to close a later year before an earlier open year', function () {
    $accounts = closeBooksAccounts($this->company);
    postCloseBooksEntry($this->company, '2025-06-01', $accounts['bank'], $accounts['income'], 50000, 'JE-2025');
    postCloseBooksEntry($this->company, '2026-06-01', $accounts['bank'], $accounts['income'], 20000, 'JE-2026');

    expect(fn () => app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password'))
        ->toThrow(ValidationException::class);

    closePeriodsThrough('2025-12-01');
    app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2025-01-01', 'password');
    closePeriodsThrough('2026-12-01');
    $close = app(CloseFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');

    expect($close->isClosed())->toBeTrue()
        ->and(app(ReportCalculator::class)->periodChange($accounts['income']->fresh(), CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'), excludeClosing: true))->toBe(20000);
});

it('refuses a close while the year still has draft entries', function () {
    seedClosedYearActivity();

    JournalEntry::create([
        'company_id' => $this->company->id,
        'entry_no' => 'JE-DRAFT',
        'entry_date' => '2026-08-01',
        'memo' => 'Draft',
    ]);

    expect(fn () => app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password'))
        ->toThrow(ValidationException::class);
});

it('refuses a wrong password and an accountant', function () {
    seedClosedYearActivity();

    expect(fn () => app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'wrong'))
        ->toThrow(ValidationException::class);

    $accountant = User::factory()->create();
    $this->company->members()->attach($accountant, ['role' => CompanyRole::Accountant->value]);

    expect(fn () => app(CloseFiscalYear::class)->handle($this->company, $accountant, '2026-01-01', 'password'))
        ->toThrow(ValidationException::class);

    $this->actingAs($accountant)
        ->get(route('fiscal-year-close.index', ['company' => $this->company->slug]))
        ->assertForbidden();
});

it('closes a non-profit surplus to unrestricted net assets', function () {
    $this->company = Company::factory()->create([
        'fiscal_year_start_month' => 1,
        'timezone' => 'UTC',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
    ]);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);

    $accounts = closeBooksAccounts($this->company);
    $unrestricted = Account::query()->where('subtype', AccountSubtype::UnrestrictedNetAssets->value)->first()
        ?? Account::query()->create([
            'company_id' => $this->company->id,
            'code' => '3105',
            'name' => 'Unrestricted Net Assets',
            'type' => AccountType::Equity,
            'subtype' => AccountSubtype::UnrestrictedNetAssets,
            'normal_balance' => AccountType::Equity->normalBalance(),
            'is_active' => true,
        ]);

    postCloseBooksEntry($this->company, '2026-03-01', $accounts['bank'], $accounts['income'], 40000, 'JE-NP');
    closePeriodsThrough('2026-12-01');

    app(CloseFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');

    $calc = app(ReportCalculator::class);
    $yearEnd = CarbonImmutable::parse('2026-12-31');

    expect($calc->balanceAsOf($unrestricted->fresh(), $yearEnd))->toBe(40000)
        ->and($calc->reportingBalanceAsOf($this->company, $accounts['income']->fresh(), $yearEnd))->toBe(0)
        ->and($calc->periodChange($accounts['income']->fresh(), CarbonImmutable::parse('2026-01-01'), $yearEnd, excludeClosing: true))->toBe(40000);
});

it('lets an owner close the year from the close page', function () {
    seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');

    Livewire::actingAs($this->owner)
        ->test('pages::fiscal-year-close.index', ['company' => $this->company])
        ->assertSee('2026-01-01')
        ->assertSee(__('Fiscal year start month'))
        ->assertSee(__('Closing account'))
        ->assertSee(__('Income statement'))
        ->call('confirm', '2026-01-01', 'close')
        ->set('password', 'password')
        ->call('submit')
        ->assertHasNoErrors();

    expect(FiscalYearClose::query()->where('company_id', $this->company->id)->first()?->isClosed())->toBeTrue();
});

it('refuses to close a fiscal year while an accounting period is still open', function () {
    seedClosedYearActivity();

    expect(fn () => app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password'))
        ->toThrow(ValidationException::class);
});

it('keeps the lock through the last closed period after a fiscal year is reopened', function () {
    seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');
    app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password');
    app(ReopenFiscalYear::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');

    Livewire::actingAs($this->owner)
        ->test('pages::companies.edit', ['company' => $this->company->fresh()])
        ->set('lockDate', '')
        ->set('lockPassword', 'password')
        ->call('confirmLockDate')
        ->assertHasErrors('lockDate');

    expect($this->company->fresh()->lock_date->toDateString())->toBe('2026-12-31');
});

it('shows the close blocker before a password is entered and rejects a wrong password', function () {
    seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');

    JournalEntry::create([
        'company_id' => $this->company->id,
        'entry_no' => 'JE-DRAFT-UI',
        'entry_date' => '2026-08-01',
        'memo' => 'Draft',
    ]);

    Livewire::actingAs($this->owner)
        ->test('pages::fiscal-year-close.index', ['company' => $this->company])
        ->assertSee(__('Review drafts'))
        ->assertDontSeeHtml('data-test="close-fiscal-year"');

    JournalEntry::query()->where('entry_no', 'JE-DRAFT-UI')->delete();

    Livewire::actingAs($this->owner)
        ->test('pages::fiscal-year-close.index', ['company' => $this->company])
        ->call('confirm', '2026-01-01', 'close')
        ->set('password', 'wrong-password')
        ->call('submit')
        ->assertHasErrors(['password']);

    expect(FiscalYearClose::query()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('lets an owner reopen the latest closed year from the close page', function () {
    seedClosedYearActivity();
    closePeriodsThrough('2026-12-01');
    app(CloseFiscalYear::class)->handle($this->company, $this->owner, '2026-01-01', 'password');

    Livewire::actingAs($this->owner)
        ->test('pages::fiscal-year-close.index', ['company' => $this->company->fresh()])
        ->assertSee(__('Reopen'))
        ->call('confirm', '2026-01-01', 'reopen')
        ->set('password', 'password')
        ->call('submit')
        ->assertHasNoErrors();

    expect(FiscalYearClose::query()->where('company_id', $this->company->id)->first()?->isClosed())->toBeFalse();
});

it('links company settings to the fiscal year close page', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::companies.edit', ['company' => $this->company])
        ->assertSee(__('Close fiscal year'))
        ->assertSeeHtml('data-test="company-year-end-close-link"')
        ->assertSeeHtml('data-test="company-fiscal-close-link"');
});

it('shows the close page to an admin and hides it from an accountant', function () {
    $admin = User::factory()->create();
    $accountant = User::factory()->create();
    $this->company->members()->attach($admin, ['role' => CompanyRole::Admin->value]);
    $this->company->members()->attach($accountant, ['role' => CompanyRole::Accountant->value]);

    $this->actingAs($admin)
        ->get(route('fiscal-year-close.index', ['company' => $this->company->slug]))
        ->assertOk();

    $ownerKeys = array_keys(\App\Support\Navigation\SidebarNavCatalog::flattenKeys($this->company, $this->owner));
    $accountantKeys = array_keys(\App\Support\Navigation\SidebarNavCatalog::flattenKeys($this->company, $accountant));

    expect($ownerKeys)->toContain('accounting.fiscal_year_close')
        ->and($accountantKeys)->not->toContain('accounting.fiscal_year_close');
});
