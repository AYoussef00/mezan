<?php

use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveJournalEntry;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\PeriodLockOverride;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/**
 * A lock date refuses posting. Warn mode and an Owner password no longer open
 * one document inside the closed period.
 */
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

    $this->owner = User::factory()->create();
    $this->accountant = User::factory()->create();
    $this->company = Company::factory()->create(['fiscal_year_start_month' => 8, 'lock_date' => '2026-07-31']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->company->members()->attach($this->accountant, ['role' => CompanyRole::Accountant->value]);

    app()->instance('current_company', $this->company);

    $this->prepaid = Account::query()->where('subtype', AccountSubtype::CurrentAsset->value)->orderBy('code')->first();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function yearEndEntryForm(Company $company, User $user)
{
    return Livewire::actingAs($user)
        ->test('pages::journal.form', ['company' => $company])
        ->set('entryDate', '2026-07-31')
        ->set('memo', 'AJE 1 — prepaid insurance')
        ->set('lines.0.account_id', test()->prepaid->id)
        ->set('lines.0.debit', '1200.00')
        ->set('lines.1.account_id', test()->expense->id)
        ->set('lines.1.credit', '1200.00');
}

it('saves a lock date as a hard block and records the change', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::companies.edit', ['company' => $this->company])
        ->set('lockDate', '2026-07-31')
        ->set('lockMode', PeriodLockMode::Warn->value)
        ->set('lockPassword', 'password')
        ->call('confirmLockDate')
        ->assertHasNoErrors();

    expect($this->company->fresh()->lockMode())->toBe(PeriodLockMode::Block);

    $log = AccountingAuditLog::withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->where('action', AuditAction::PeriodLockChanged->value)
        ->latest('sequence')
        ->first();

    expect($log->payload['mode_to'])->toBe('block');
});

it('defaults existing companies to Block', function () {
    expect($this->company->fresh()->lockMode())->toBe(PeriodLockMode::Block);
});

it('refuses a locked date even when the company was saved in Warn mode', function () {
    $this->company->update(['lock_mode' => PeriodLockMode::Warn]);

    yearEndEntryForm($this->company->fresh(), $this->accountant)
        ->call('postEntry')
        ->assertHasErrors('lines')
        ->assertSet('periodLockRetryAction', null)
        ->assertNoRedirect();

    expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(0);
});

it('blocks a member who is not an Owner or Admin in Block mode', function () {
    yearEndEntryForm($this->company, $this->accountant)
        ->call('postEntry')
        ->assertHasErrors('lines')
        ->assertSet('periodLockRetryAction', null);

    expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(0);
});

it('does not let an Owner override a locked date with a password', function () {
    yearEndEntryForm($this->company, $this->owner)
        ->call('postEntry')
        ->assertHasErrors('lines')
        ->assertSet('periodLockRetryAction', null)
        ->assertNoRedirect();

    expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(0)
        ->and(AccountingAuditLog::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('action', AuditAction::PeriodLockOverridden->value)
            ->count())->toBe(0);
});

it('keeps a posted entry immutable inside a locked period', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-CLOSED', 'entry_date' => '2026-07-20', 'memo' => 'Posted']);
    $entry->lines()->createMany([
        ['account_id' => $this->prepaid->id, 'debit_cents' => 5000, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => $this->expense->id, 'debit_cents' => 0, 'credit_cents' => 5000, 'line_order' => 1],
    ]);
    $this->company->update(['lock_date' => null]);
    app(JournalPoster::class)->post($entry);
    $this->company->update(['lock_date' => '2026-07-31']);
    $before = $entry->fresh()->lines->map->getRawOriginal()->all();

    Livewire::actingAs($this->owner)
        ->test('pages::journal.form', ['company' => $this->company->fresh(), 'entry' => $entry->fresh()])
        ->assertNoRedirect()
        ->set('lines.0.debit', '60.00')
        ->set('lines.1.credit', '60.00')
        ->call('saveChanges')
        ->assertHasErrors('lines')
        ->assertSet('periodLockRetryAction', null)
        ->assertNoRedirect();

    expect(fn () => PeriodLockOverride::run($this->company, fn () => app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-07-20',
        'memo' => 'Attempted correction',
        'lines' => [
            ['account_id' => $this->prepaid->id, 'debit_cents' => 6000, 'credit_cents' => 0],
            ['account_id' => $this->expense->id, 'debit_cents' => 0, 'credit_cents' => 6000],
        ],
    ], $entry->fresh())))->toThrow(PostedRecordLockedException::class);

    expect($entry->fresh()->lines->map->getRawOriginal()->all())->toBe($before)
        ->and($entry->fresh()->memo)->toBe('Posted');
});

it('never overrides the lock for the API, even in Warn mode', function () {
    $this->company->update(['lock_mode' => PeriodLockMode::Warn]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/journal-entries', [
        'entry_date' => '2026-07-31',
        'memo' => 'API year-end entry',
        'lines' => [
            ['account_id' => $this->prepaid->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->expense->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ], ['Authorization' => "Bearer {$plain}"])->assertStatus(422);
});

it('keeps a locked date closed even while an override scope is open', function () {
    $other = Company::factory()->create(['lock_date' => '2026-07-31']);
    $date = Carbon::parse('2026-07-15');

    [$result] = PeriodLockOverride::run($this->company, fn () => [
        $this->company->isLockedFor($date),
        $other->isLockedFor($date),
    ]);

    expect($result)->toBe([true, true])
        ->and($this->company->isLockedFor($date))->toBeTrue()
        ->and(PeriodLockOverride::isActive())->toBeFalse();
});

it('leaves the poster refusing a closed-period date', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-X', 'entry_date' => '2026-07-31']);
    $entry->lines()->createMany([
        ['account_id' => $this->prepaid->id, 'debit_cents' => 100, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => $this->expense->id, 'debit_cents' => 0, 'credit_cents' => 100, 'line_order' => 1],
    ]);

    expect(fn () => app(JournalPoster::class)->post($entry))->toThrow(PeriodLockedException::class);
});

it('refuses a locked transfer instead of offering an override', function () {
    $this->company->update(['lock_mode' => PeriodLockMode::Warn]);

    $chequing = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $savings = app(SaveAccount::class)->handle([
        'code' => '1011', 'name' => 'Savings', 'subtype' => AccountSubtype::Bank->value,
    ]);

    Livewire::actingAs($this->accountant)
        ->test('pages::transfers.form', ['company' => $this->company->fresh()])
        ->set('from_account_id', $chequing->id)
        ->set('to_account_id', $savings->id)
        ->set('transfer_date', '2026-07-31')
        ->set('from_amount', '500.00')
        ->set('to_amount', '500.00')
        ->call('postTransfer')
        ->assertHasErrors()
        ->assertSet('periodLockRetryAction', null);

    expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(0);
});

it('keeps the closed-period dialog on every form that used to offer an override', function () {
    $pages = collect(File::allFiles(resource_path('views/pages')))
        ->filter(fn ($file) => str_contains($file->getContents(), 'use HandlesPeriodLockOverride;'));

    expect($pages)->not->toBeEmpty();

    foreach ($pages as $page) {
        expect($page->getContents())->toContain('<x-period-lock-override :company="$company" :message="$periodLockMessage" />');
    }
});
