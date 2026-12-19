<?php

use App\Actions\Accounting\CloseAccountingPeriod;
use App\Actions\Accounting\ReopenAccountingPeriod;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountingPeriodClose;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-04-15 12:00:00');

    $this->owner = User::factory()->create();
    $this->company = Company::factory()->create(['fiscal_year_start_month' => 1, 'timezone' => 'UTC']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->owner);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function postPeriodEntry(string $date, string $number): JournalEntry
{
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();

    $entry = JournalEntry::create([
        'company_id' => test()->company->id,
        'entry_no' => $number,
        'entry_date' => $date,
        'memo' => $number,
    ]);

    $entry->lines()->createMany([
        ['account_id' => $bank->id, 'debit_cents' => 10000, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 10000, 'line_order' => 1],
    ]);

    return app(JournalPoster::class)->post($entry->fresh(['lines']));
}

it('closes a completed month, locks through month end, and blocks later posting', function () {
    postPeriodEntry('2026-03-10', 'JE-MAR');

    $close = app(CloseAccountingPeriod::class)->handle($this->company, $this->owner, '2026-03-01', 'password');

    expect($close->isClosed())->toBeTrue()
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-03-31')
        ->and($this->company->fresh()->lockMode())->toBe(PeriodLockMode::Block);

    expect(fn () => postPeriodEntry('2026-03-20', 'JE-LATE'))
        ->toThrow(PeriodLockedException::class);
});

it('refuses to close a later month before the earlier open month', function () {
    postPeriodEntry('2026-02-10', 'JE-FEB');
    postPeriodEntry('2026-03-10', 'JE-MAR');

    expect(fn () => app(CloseAccountingPeriod::class)->handle($this->company, $this->owner, '2026-03-01', 'password'))
        ->toThrow(ValidationException::class);

    app(CloseAccountingPeriod::class)->handle($this->company, $this->owner, '2026-02-01', 'password');
    $close = app(CloseAccountingPeriod::class)->handle($this->company->fresh(), $this->owner, '2026-03-01', 'password');

    expect($close->isClosed())->toBeTrue();
});

it('reopens only the latest closed month and restores the previous lock', function () {
    postPeriodEntry('2026-02-10', 'JE-FEB');
    postPeriodEntry('2026-03-10', 'JE-MAR');

    app(CloseAccountingPeriod::class)->handle($this->company, $this->owner, '2026-02-01', 'password');
    app(CloseAccountingPeriod::class)->handle($this->company->fresh(), $this->owner, '2026-03-01', 'password');

    expect(fn () => app(ReopenAccountingPeriod::class)->handle($this->company->fresh(), $this->owner, '2026-02-01', 'password'))
        ->toThrow(ValidationException::class);

    $reopened = app(ReopenAccountingPeriod::class)->handle($this->company->fresh(), $this->owner, '2026-03-01', 'password');

    expect($reopened->isClosed())->toBeFalse()
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-02-28');
});

it('lets the next year close its months after an earlier year was closed without month records', function () {
    postPeriodEntry('2025-06-10', 'JE-2025');
    FiscalYearClose::query()->create([
        'company_id' => $this->company->id,
        'fiscal_year_start' => '2025-01-01',
        'fiscal_year_end' => '2025-12-31',
        'closed_by_user_id' => $this->owner->id,
        'closed_at' => now(),
        'lock_advanced' => true,
    ]);
    $this->company->update(['lock_date' => '2025-12-31']);
    postPeriodEntry('2026-01-10', 'JE-2026');

    $close = app(CloseAccountingPeriod::class)->handle($this->company->fresh(), $this->owner, '2026-01-01', 'password');

    expect($close->isClosed())->toBeTrue()
        ->and($this->company->fresh()->lock_date->toDateString())->toBe('2026-01-31');
});

it('lets an owner close a month from the close page', function () {
    postPeriodEntry('2026-03-10', 'JE-MAR');

    Livewire::actingAs($this->owner)
        ->test('pages::fiscal-year-close.index', ['company' => $this->company])
        ->assertSee('2026-03-01')
        ->call('confirm', '2026-03-01', 'close-period')
        ->set('password', 'password')
        ->call('submit')
        ->assertHasNoErrors();

    expect(AccountingPeriodClose::query()->whereDate('period_start', '2026-03-01')->first()?->isClosed())->toBeTrue();
});
