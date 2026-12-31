<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['fiscal_year_start_month' => 1]);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();

    postTrialBalanceEntry($this->company, '2026-01-15', [
        [$this->bank->id, 100000, 0],
        [$this->income->id, 0, 100000],
    ]);
    postTrialBalanceEntry($this->company, '2026-03-10', [
        [$this->expense->id, 25000, 0],
        [$this->bank->id, 0, 25000],
    ]);

    $this->calc = app(ReportCalculator::class);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function postTrialBalanceEntry(Company $company, string $date, array $lines): void
{
    $entry = JournalEntry::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'entry_no' => uniqid('JE-'),
        'entry_date' => $date,
        'is_posted' => true,
        'posted_at' => now(),
    ]);

    foreach ($lines as $i => $line) {
        $entry->lines()->create([
            'account_id' => $line[0],
            'debit_cents' => $line[1],
            'credit_cents' => $line[2],
            'line_order' => $i,
        ]);
    }
}

function trialBalanceColumnTotals(iterable $rows, string $balanceKey): array
{
    $debit = 0;
    $credit = 0;

    foreach ($rows as $row) {
        $balance = $row[$balanceKey];
        $debitNormal = $row['account']->normal_balance->value === 'debit';

        if ($debitNormal) {
            $balance > 0 ? $debit += $balance : $credit += -$balance;
        } else {
            $balance > 0 ? $credit += $balance : $debit += -$balance;
        }
    }

    return [$debit, $credit];
}

it('balances opening, period, and closing columns', function () {
    $rows = $this->calc->trialBalancePeriod(
        $this->company,
        CarbonImmutable::parse('2026-03-01'),
        CarbonImmutable::parse('2026-03-31'),
    );

    [$openingDr, $openingCr] = trialBalanceColumnTotals($rows, 'opening');
    [$closingDr, $closingCr] = trialBalanceColumnTotals($rows, 'closing');
    $periodDr = $rows->sum('period_debit');
    $periodCr = $rows->sum('period_credit');

    expect($openingDr)->toBe($openingCr)
        ->and($periodDr)->toBe($periodCr)
        ->and($closingDr)->toBe($closingCr)
        ->and($periodDr)->toBe(25000);
});

it('matches the as-of trial balance on the closing date', function () {
    $end = CarbonImmutable::parse('2026-03-31');
    $period = $this->calc->trialBalancePeriod($this->company, CarbonImmutable::parse('2026-01-01'), $end)
        ->keyBy(fn ($row) => $row['account']->id);
    $asOf = $this->calc->trialBalance($this->company, $end)
        ->keyBy(fn ($row) => $row['account']->id);

    foreach ($asOf as $id => $row) {
        expect($period[$id]['closing'])->toBe($row['balance']);
    }
});

it('opens income at zero on the fiscal year start and carries the bank forward', function () {
    $rows = $this->calc->trialBalancePeriod(
        $this->company,
        CarbonImmutable::parse('2026-03-01'),
        CarbonImmutable::parse('2026-03-31'),
    )->keyBy(fn ($row) => $row['account']->id);

    expect($rows[$this->income->id]['opening'])->toBe(100000)
        ->and($rows[$this->income->id]['period_credit'])->toBe(0)
        ->and($rows[$this->income->id]['closing'])->toBe(100000)
        ->and($rows[$this->bank->id]['opening'])->toBe(100000)
        ->and($rows[$this->bank->id]['period_credit'])->toBe(25000)
        ->and($rows[$this->bank->id]['closing'])->toBe(75000)
        ->and($rows[$this->expense->id]['opening'])->toBe(0)
        ->and($rows[$this->expense->id]['period_debit'])->toBe(25000)
        ->and($rows[$this->expense->id]['closing'])->toBe(25000);
});

it('shows from and to date filters on the trial balance page', function () {
    Livewire::withQueryParams(['start' => '2026-03-01', 'end' => '2026-03-31'])
        ->test('pages::reports.trial-balance', ['company' => $this->company])
        ->assertOk()
        ->assertSee(__('From'))
        ->assertSee(__('To'))
        ->assertSee(__('Opening'))
        ->assertSee(__('Closing'))
        ->assertSet('startDate', '2026-03-01')
        ->assertSet('endDate', '2026-03-31')
        ->assertSee($this->expense->name);
});

it('maps a legacy as-of link onto the fiscal year through that date', function () {
    Livewire::withQueryParams(['as_of' => '2026-03-31'])
        ->test('pages::reports.trial-balance', ['company' => $this->company])
        ->assertSet('startDate', '2026-01-01')
        ->assertSet('endDate', '2026-03-31');
});
