<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Accounting\UpdateJournalEntryHeader;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Exceptions\Posting\LinkedJournalEntryException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Reconciliation\BankReconciliationService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Journal\JournalSnapshot;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->fees = Account::query()->where('code', '6010')->first(); // Bank Charges

    $this->rec = app(BankReconciliationService::class)->begin(
        $this->bank,
        Carbon::parse('2026-09-30'),
        0,
        ['cents' => 600, 'date' => Carbon::parse('2026-09-30'), 'account_id' => $this->fees->id],
    );

    $this->entry = $this->rec->serviceChargeEntry()->firstOrFail()->load('lines');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('keeps the reconciliation link without offering edits on the show page', function () {
    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $this->entry])
        ->assertDontSeeHtml('data-test="edit-entry-button"')
        ->assertDontSeeHtml('data-test="edit-entry-menu-item"')
        ->assertSeeHtml('data-test="view-source-button"')
        ->assertSee('Bank reconciliation')
        ->assertDontSeeHtml('data-test="void-entry-button"');
});

it('links an in-progress reconciliation to the reconcile screen for its bank account', function () {
    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $this->entry])
        ->assertSet('sourceUrl', route('banking.reconcile', ['company' => $this->company->slug, 'account' => $this->bank->id]));
});

it('redirects the reconciliation edit URL to the read-only journal entry', function () {
    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $this->entry])
        ->assertRedirect(route('journal.show', ['company' => $this->company->slug, 'entry' => $this->entry->id]));
});

it('protects the header, cleared line and reconciliation even before completion', function (bool $complete) {
    if ($complete) {
        $this->rec->forceFill(['ending_balance_cents' => -600])->save();
        app(BankReconciliationService::class)->complete($this->rec->fresh());
    }

    $before = JournalSnapshot::capture();
    $reconciliation = $this->rec->fresh()->getRawOriginal();
    $bankLine = $this->entry->fresh('lines')->lines->firstWhere('account_id', $this->bank->id);
    expect($bankLine->cleared_at)->not->toBeNull()
        ->and($bankLine->bank_reconciliation_id)->toBe($this->rec->id)
        ->and($this->rec->fresh()->markedLineIds())->toContain($bankLine->id);

    expect(fn () => app(UpdateJournalEntryHeader::class)->handle($this->entry, [
        'entry_date' => '2026-09-15',
        'entry_no' => 'JE-CHANGED',
        'memo' => 'Monthly account fee',
    ]))->toThrow(PostedRecordLockedException::class);

    expect(JournalSnapshot::capture())->toBe($before)
        ->and($this->rec->fresh()->getRawOriginal())->toBe($reconciliation);
})->with(['in progress' => false, 'completed' => true]);

it('still refuses a full line rebuild through the save action', function () {
    $before = JournalSnapshot::capture();
    $save = fn () => app(SaveJournalEntry::class)->handle([
        'entry_no' => $this->entry->entry_no,
        'entry_date' => '2026-09-15',
        'memo' => 'tampered',
        'lines' => [
            ['account_id' => $this->fees->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ], $this->entry);

    expect($save)->toThrow(PostedRecordLockedException::class);
    expect(JournalSnapshot::capture())->toBe($before);
});

it('rejects header edits on other source-linked entries', function () {
    $deposit = Deposit::create([
        'bank_account_id' => $this->bank->id,
        'deposit_no' => 'DEP-HDR-1',
        'deposit_date' => now()->toDateString(),
    ]);

    $entry = JournalEntry::create([
        'entry_no' => 'JE-DEP-1',
        'entry_date' => now()->toDateString(),
        'memo' => 'Deposit',
        'source_type' => Deposit::class,
        'source_id' => $deposit->id,
    ]);

    $update = fn () => app(UpdateJournalEntryHeader::class)->handle($entry, [
        'entry_date' => now()->subDay()->toDateString(),
        'memo' => 'moved',
    ]);

    expect($update)->toThrow(LinkedJournalEntryException::class);

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->assertRedirect(route('deposits.show', ['company' => $this->company->slug, 'deposit' => $deposit->id]));
});
