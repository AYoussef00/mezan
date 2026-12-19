<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Exceptions\Posting\LinkedJournalEntryException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use Livewire\Livewire;
use Tests\Feature\Journal\JournalSnapshot;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function makeJournalSourceDraft(array $source = []): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => 'JE-MANUAL-1',
        'entry_date' => now()->subDays(3)->toDateString(),
        'memo' => 'Manual entry',
        ...$source,
    ]);

    $entry->lines()->createMany([
        ['account_id' => test()->bank->id, 'debit_cents' => 10000, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => test()->income->id, 'debit_cents' => 0, 'credit_cents' => 10000, 'line_order' => 1],
    ]);

    return $entry->fresh('lines');
}

function makeSourceLinkedEntry(): array
{
    $deposit = Deposit::create([
        'bank_account_id' => test()->bank->id,
        'deposit_no' => 'DEP-LOCK-1',
        'deposit_date' => now()->toDateString(),
    ]);

    $entry = makeJournalSourceDraft(['source_type' => Deposit::class, 'source_id' => $deposit->id]);

    return [app(JournalPoster::class)->post($entry), $deposit];
}

it('redirects posted source edits to read-only detail with the source still available', function () {
    [$entry, $deposit] = makeSourceLinkedEntry();

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->assertRedirect(route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]));

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->assertSet('sourceUrl', route('deposits.show', ['company' => $this->company->slug, 'deposit' => $deposit->id]));
});

it('still loads the edit form for a manual draft', function () {
    $entry = makeJournalSourceDraft();

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->assertNoRedirect()
        ->assertSet('memo', 'Manual entry');

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->assertSeeHtml('data-test="edit-entry-button"')
        ->assertSeeHtml('data-test="edit-entry-menu-item"');
});

it('shows a View source link and hides Edit/Void/Reverse for a source-linked entry', function () {
    [$entry] = makeSourceLinkedEntry();

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->assertSeeHtml('data-test="view-source-button"')
        ->assertDontSeeHtml('data-test="edit-entry-button"')
        ->assertDontSeeHtml('data-test="void-entry-button"')
        ->assertDontSeeHtml('data-test="reverse-entry-button"');
});

it('duplicates the source deposit (not a manual JE) for a deposit-linked entry', function () {
    [$entry, $deposit] = makeSourceLinkedEntry();

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->assertSet('duplicateUrl', route('deposits.create', ['company' => $this->company->slug, 'from' => $deposit->id]))
        ->assertSeeHtml('data-test="duplicate-entry-button"');
});

it('duplicates the journal entry itself for a manual entry', function () {
    $entry = app(JournalPoster::class)->post(makeJournalSourceDraft());

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->assertSet('duplicateUrl', route('journal.create', ['company' => $this->company->slug, 'from' => $entry->id]))
        ->assertSeeHtml('data-test="duplicate-entry-button"');
});

it('hides Duplicate for a source-linked entry whose document has no duplicate flow', function () {
    $entry = app(JournalPoster::class)->post(makeJournalSourceDraft(['source_type' => Invoice::class, 'source_id' => 999]));

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry->fresh()])
        ->assertSet('duplicateUrl', null)
        ->assertDontSeeHtml('data-test="duplicate-entry-button"');
});

it('hides both edit links but retains explicit reversal actions on a posted manual entry', function () {
    $entry = app(JournalPoster::class)->post(makeJournalSourceDraft());

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->assertRedirect(route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]))
        ->assertSet('editLockToken', null);

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->assertDontSeeHtml('data-test="edit-entry-button"')
        ->assertDontSeeHtml('data-test="edit-entry-menu-item"')
        ->assertSeeHtml('data-test="void-entry-button"')
        ->assertSeeHtml('data-test="reverse-entry-button"')
        ->assertDontSeeHtml('data-test="view-source-button"');
});

it('refuses to void a source-linked entry from the journal', function () {
    [$entry] = makeSourceLinkedEntry();

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->call('void')
        ->assertStatus(403);
});

it('refuses to reverse a source-linked entry from the journal', function () {
    [$entry] = makeSourceLinkedEntry();

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->call('reverse')
        ->assertStatus(403);
});

it('throws when the save action is handed a source-linked entry', function () {
    [$entry] = makeSourceLinkedEntry();
    $before = JournalSnapshot::capture();

    $save = fn () => app(SaveJournalEntry::class)->handle([
        'entry_no' => $entry->entry_no,
        'entry_date' => $entry->entry_date->toDateString(),
        'memo' => 'tampered',
        'lines' => [
            ['account_id' => $this->bank->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ], $entry);

    expect($save)->toThrow(PostedRecordLockedException::class);
    expect(JournalSnapshot::capture())->toBe($before);
});

it('reloads the source link before rebuilding a stale draft', function () {
    $entry = makeJournalSourceDraft();
    $entry->fresh()->update(['source_type' => Deposit::class, 'source_id' => 1]);
    $before = JournalSnapshot::capture();

    expect(fn () => app(SaveJournalEntry::class)->handle([
        'entry_date' => now()->toDateString(),
        'lines' => [],
    ], $entry))->toThrow(LinkedJournalEntryException::class);

    expect(JournalSnapshot::capture())->toBe($before);
});

it('still saves a manual draft through the save action', function () {
    $entry = makeJournalSourceDraft();

    $updated = app(SaveJournalEntry::class)->handle([
        'entry_no' => $entry->entry_no,
        'entry_date' => $entry->entry_date->toDateString(),
        'memo' => 'still editable',
        'lines' => [
            ['account_id' => $this->bank->id, 'debit_cents' => 7000, 'credit_cents' => 0],
            ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 7000],
        ],
    ], $entry);

    expect($updated->memo)->toBe('still editable')
        ->and($updated->totalDebitsCents())->toBe(7000);
});
