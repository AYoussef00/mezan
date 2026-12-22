<?php

use App\Enums\AccountSubtype;
use App\Enums\FundType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Classification;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\Fund;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

afterEach(function () {
    app()->forgetInstance('current_company');
});

function scaleReportEntry(Account $debit, Account $credit, string $date, int $cents, array $dimensions = [], array $source = [], bool $posted = true): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => uniqid('PERF-'),
        'entry_date' => $date,
        'is_posted' => false,
        ...$source,
    ]);
    $entry->lines()->create(['account_id' => $debit->id, 'debit_cents' => $cents, 'line_order' => 0, ...$dimensions]);
    $entry->lines()->create(['account_id' => $credit->id, 'credit_cents' => $cents, 'line_order' => 1, ...$dimensions]);
    if ($posted) {
        $entry->update(['is_posted' => true, 'posted_at' => now()]);
    }

    return $entry;
}

it('keeps monthly budget ledger reads bounded as the chart grows', function () {
    $company = Company::factory()->create(['fiscal_year_start_month' => 7]);
    app()->instance('current_company', $company);
    $bank = Account::where('subtype', AccountSubtype::Bank)->firstOrFail();
    $income = Account::where('subtype', AccountSubtype::Income)->firstOrFail();
    $class = Classification::create(['name' => 'Sales', 'is_active' => true]);
    $budget = Budget::create(['name' => 'Sales', 'fiscal_year' => 2026, 'class_id' => $class->id]);
    $budget->lines()->create(['account_id' => $income->id, 'month_1_cents' => 1000]);
    scaleReportEntry($bank, $income, '2026-07-01', 1250, ['class_id' => $class->id]);
    scaleReportEntry($bank, $income, '2027-06-30', 400, ['class_id' => $class->id]);
    scaleReportEntry($bank, $income, '2026-08-15', 9000);

    $page = Livewire::test('pages::reports.budget-vs-actual-by-month', ['company' => $company])->instance();
    $measure = function () use ($page, $income): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $report = $page->report();
            $reads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'journal_lines'))->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $row = collect($report['income']['rows'])->firstWhere('code', $income->code);
        expect($row['cells'][1])->toBe(250)
            ->and($row['cells'][12])->toBe(400)
            ->and($row['total'])->toBe(650);

        return $reads;
    };

    $before = $measure();
    foreach (range(1, 20) as $i) {
        expensePaidFromAccount("P$i", "Extra expense $i", AccountSubtype::Expense);
    }

    expect($before)->toBeGreaterThan(0)->toBeLessThanOrEqual(12)
        ->and($measure())->toBe($before);
});

it('keeps paginated and streamed GL totals in the same books as their rows', function () {
    $company = Company::factory()->create(['fiscal_year_start_month' => 7]);
    foreach ([Company::factory()->create(), $company] as $tenant) {
        app()->instance('current_company', $tenant);
        $bank = Account::where('subtype', AccountSubtype::Bank)->firstOrFail();
        $income = Account::where('subtype', AccountSubtype::Income)->firstOrFail();
        scaleReportEntry($bank, $income, '2026-07-02', $tenant === $company ? 1200 : 90000);
    }
    scaleReportEntry($bank, $income, '2026-06-30', 500);
    scaleReportEntry($bank, $income, '2026-07-03', 7000, posted: false);
    $calc = app(ReportCalculator::class);
    $start = CarbonImmutable::parse('2026-07-01');
    $end = $start->endOfMonth();
    foreach ([$calc->generalLedgerAllAccountsPaginated($start, $end, 10),
        $calc->generalLedgerAllAccountsStreamReport($start, $end)] as $report) {
        expect($report)->toMatchArray(['entry_count' => 1, 'line_count' => 2, 'total_debit' => 1200, 'total_credit' => 1200]);
        expect(collect($report['entries'])->sole()['total_debit'])->toBe(1200);
    }

    $this->expectsDatabaseQueryCount(4);
    $balances = $calc->trialBalance($company, $end)->pluck('balance', 'account.id');
    expect($balances[$bank->id])->toBe(1700)->and($balances[$income->id])->toBe(1200);
});

it('matches per-account accrual activity in one tenant-scoped query', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    scaleReportEntry(
        Account::where('subtype', AccountSubtype::Expense)->firstOrFail(),
        Account::where('subtype', AccountSubtype::Income)->firstOrFail(),
        '2026-04-10', 99000,
    );

    app()->instance('current_company', $company);
    $income = Account::where('subtype', AccountSubtype::Income)->firstOrFail();
    $expense = Account::where('subtype', AccountSubtype::Expense)->firstOrFail();
    $class = Classification::create(['name' => 'Sales', 'is_active' => true]);
    $location = Location::create(['name' => 'East', 'is_active' => true]);
    $fund = Fund::create(['name' => 'Grant', 'fund_type' => FundType::Restricted]);
    $tags = ['class_id' => $class->id, 'location_id' => $location->id, 'fund_id' => $fund->id];

    scaleReportEntry($expense, $income, '2026-04-10', 1200, $tags);
    scaleReportEntry($income, $expense, '2026-04-11', 200, $tags);
    scaleReportEntry($expense, $income, '2026-04-12', 800, $tags, posted: false);
    scaleReportEntry($expense, $income, '2026-05-02', 1600, $tags);
    $close = scaleReportEntry($income, $expense, '2026-04-30', 1000, $tags, ['source_type' => FiscalYearClose::class]);
    scaleReportEntry($expense, $income, '2026-05-01', 1000, $tags, ['reverses_entry_id' => $close->id]);
    foreach (array_keys($tags) as $key) {
        scaleReportEntry($expense, $income, '2026-04-15', 100, [...$tags, $key => null]);
    }

    $calc = app(ReportCalculator::class);
    $start = CarbonImmutable::parse('2026-04-01');
    $end = $start->endOfMonth();
    $expected = [];
    foreach ([$income, $expense] as $account) {
        $expected[$account->id] = $calc->periodChange($account, $start, $end, $class->id, $location->id, $fund->id, excludeClosing: true);
    }

    expect($expected)->toEqual([$income->id => 1000, $expense->id => 1000])
        ->and($calc->periodChangesByAccount($company, $start, $end))->toEqual([$income->id => 1300, $expense->id => 1300])
        ->and($calc->periodChangesByAccount($company, $end->addDay()->startOfDay(), $end->addMonthNoOverflow()))->toEqual([$income->id => 1600, $expense->id => 1600]);

    $this->expectsDatabaseQueryCount(1);
    expect($calc->periodChangesByAccount($company, $start, $end, $class->id, $location->id, $fund->id))->toEqual($expected);
});
