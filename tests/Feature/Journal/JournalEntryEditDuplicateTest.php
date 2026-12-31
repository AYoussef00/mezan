<?php

use App\Actions\Accounting\DeleteDraftJournalEntry;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Accounting\UpdateJournalEntryHeader;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Journal\JournalSnapshot;

beforeEach(function () {
    // Pinned: entries dated a few days back must not cross into a prior fiscal year (which opens the back-dated warning dialog).
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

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

function makeJournalEditDraft(int $cents = 10000): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => 'JE-SRC-1',
        'entry_date' => now()->subDays(3)->toDateString(),
        'memo' => 'Cost allocation',
    ]);

    $entry->lines()->createMany([
        ['account_id' => test()->bank->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => test()->income->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1],
    ]);

    return $entry->fresh('lines');
}

function makePostedEntry(): JournalEntry
{
    return app(JournalPoster::class)->post(makeJournalEditDraft());
}

it('prefills a new entry from a source entry with a fresh number and today\'s date', function () {
    $source = makePostedEntry();

    $component = Livewire::withQueryParams(['from' => $source->id])
        ->test('pages::journal.form', ['company' => $this->company]);

    $component
        ->assertSet('entry', null)
        ->assertSet('memo', 'Cost allocation')
        ->assertSet('entryDate', $this->company->currentDateTime()->toDateString())
        ->assertCount('lines', 2)
        ->assertSet('lines.0.account_id', $this->bank->id)
        ->assertSet('lines.0.debit', '100.00')
        ->assertSet('lines.1.account_id', $this->income->id)
        ->assertSet('lines.1.credit', '100.00');

    expect($component->get('entryNo'))->not->toBe('JE-SRC-1');
});

it('saves the duplicate as a new entry without touching the source', function () {
    $source = makePostedEntry();

    Livewire::withQueryParams(['from' => $source->id])
        ->test('pages::journal.form', ['company' => $this->company])
        ->call('postEntry');

    $entries = JournalEntry::query()->orderBy('id')->get();

    expect($entries)->toHaveCount(2);

    $duplicate = $entries->last();

    expect($duplicate->id)->not->toBe($source->id)
        ->and($duplicate->entry_no)->not->toBe('JE-SRC-1')
        ->and($duplicate->lines)->toHaveCount(2);

    $source->refresh();
    expect($source->entry_no)->toBe('JE-SRC-1')
        ->and($source->lines)->toHaveCount(2);
});

it('ignores from= when the source entry belongs to another company', function () {
    $otherCompany = Company::factory()->create();
    app()->instance('current_company', $otherCompany);

    $otherEntry = JournalEntry::create([
        'entry_no' => 'JE-OTHER-1',
        'entry_date' => now()->toDateString(),
        'memo' => 'Other co entry',
    ]);

    app()->instance('current_company', $this->company);

    Livewire::withQueryParams(['from' => $otherEntry->id])
        ->test('pages::journal.form', ['company' => $this->company])
        ->assertSet('memo', '')
        ->assertSet('lines.0.account_id', null);
});

it('saves a draft header without rebuilding lines and posts edited amounts once', function () {
    $entry = makeJournalEditDraft();
    $ids = $entry->lines->modelKeys();
    $entry = app(UpdateJournalEntryHeader::class)->handle($entry, [
        'entry_no' => 'JE-DRAFT',
        'entry_date' => '2026-10-13',
        'memo' => 'Updated draft',
    ]);
    expect($entry->lines->modelKeys())->toBe($ids)
        ->and($entry->entry_no)->toBe('JE-DRAFT')
        ->and($entry->memo)->toBe('Updated draft')
        ->and($entry->entry_date->toDateString())->toBe('2026-10-13');

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->assertNoRedirect()
        ->assertSeeHtml('data-test="save-draft-button"')
        ->set('lines.0.debit', '200.00')
        ->set('lines.1.credit', '200.00')
        ->call('postEntry')
        ->assertHasNoErrors()
        ->assertRedirect();

    $entry->refresh();

    expect($entry->is_posted)->toBeTrue()
        ->and($entry->totalDebitsCents())->toBe(20000)
        ->and($entry->totalCreditsCents())->toBe(20000);

    expect($this->bank->fresh()->balance_cents)->toBe(20000)
        ->and($this->income->fresh()->balance_cents)->toBe(20000);
});

it('edits a posted entry in place and recomputes balances', function () {
    $entry = makePostedEntry();

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->assertSet('isPosted', true)
        ->assertSeeHtml('data-test="save-changes-button"')
        ->set('lines.0.debit', '200.00')
        ->set('lines.1.credit', '200.00')
        ->call('saveChanges')
        ->assertHasNoErrors()
        ->assertRedirect();

    $entry->refresh();

    expect($entry->is_posted)->toBeTrue()
        ->and($entry->totalDebitsCents())->toBe(20000)
        ->and($entry->totalCreditsCents())->toBe(20000);

    expect($this->bank->fresh()->balance_cents)->toBe(20000)
        ->and($this->income->fresh()->balance_cents)->toBe(20000)
        ->and($entry->lines()->where('is_posted', true)->count())->toBe(2);

    expect(fn () => $entry->lines()->first()->update(['memo' => 'tampered']))
        ->toThrow(PostedRecordLockedException::class);
});

it('refuses to save a posted entry that no longer balances', function () {
    $entry = makePostedEntry();

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->set('lines.0.debit', '250.00')
        ->call('saveChanges')
        ->assertHasErrors('lines');

    $entry->refresh();

    expect($entry->totalDebitsCents())->toBe(10000)
        ->and($entry->totalCreditsCents())->toBe(10000);
});

it('refuses saveChanges on a stale draft form after the entry was posted', function () {
    config(['edit_locks.enabled' => false]);
    $entry = makeJournalEditDraft();
    $form = Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->set('lines.0.debit', '250.00')
        ->set('lines.1.credit', '250.00');

    app(JournalPoster::class)->post($entry->fresh());
    $before = JournalSnapshot::capture();
    $form->call('saveChanges')->assertStatus(403);

    expect(JournalSnapshot::capture())->toBe($before);
});

it('stops stale form writes before inline contact creation or posting', function (string $action) {
    config(['edit_locks.enabled' => false]);
    $entry = makeJournalEditDraft();
    $ar = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->firstOrFail();
    $form = Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $entry])
        ->set('entryNo', 'JE-CHANGED')
        ->set('memo', 'Never save')
        ->set('lines.0.account_id', $ar->id)
        ->set('lines.0.contact_query', 'Stale form customer')
        ->call('startNewLineContact', 0)
        ->set('lines.0.debit', '250.00')
        ->set('lines.1.credit', '250.00');

    app(JournalPoster::class)->post($entry->fresh());
    $before = JournalSnapshot::capture();
    $form->call($action)
        ->assertDispatched('toast-show')
        ->assertRedirect(route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]));

    expect(JournalSnapshot::capture())->toBe($before)
        ->and(Contact::query()->where('display_name', 'Stale form customer')->exists())->toBeFalse();
})->with(['saveDraft', 'postEntry', 'confirmBackdated']);

it('rechecks a stale draft under lock before each journal action', function () {
    $entry = makeJournalEditDraft();
    $staleHeader = $entry->fresh();
    $staleDelete = $entry->fresh();
    app(JournalPoster::class)->post($entry->fresh());
    $before = JournalSnapshot::capture();
    $data = [
        'entry_no' => 'JE-CHANGED',
        'entry_date' => '2026-10-14',
        'memo' => 'Do not save',
        'is_posted' => false,
        'posted_at' => null,
        'lines' => [
            ['account_id' => $this->bank->id, 'debit_cents' => 25000],
            ['account_id' => $this->income->id, 'credit_cents' => 25000],
        ],
    ];

    expect(fn () => app(SaveJournalEntry::class)->handle($data, $entry))->toThrow(PostedRecordLockedException::class);
    expect(JournalSnapshot::capture())->toBe($before);

    $updated = app(UpdateJournalEntryHeader::class)->handle($staleHeader, $data);
    expect($updated->isPosted())->toBeTrue()
        ->and($updated->memo)->toBe('Do not save')
        ->and($updated->totalDebitsCents())->toBe(10000);

    expect(fn () => app(DeleteDraftJournalEntry::class)->handle($staleDelete))->toThrow(PostedRecordLockedException::class);
    expect($entry->fresh()->isPosted())->toBeTrue()
        ->and($entry->fresh()->lines)->toHaveCount(2);
});

it('keeps the explicit draft reversal workflow available without editing posted lines', function () {
    $entry = makePostedEntry();
    $before = JournalSnapshot::capture();
    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $entry])
        ->call('reverse')
        ->assertRedirect();

    $reversal = JournalEntry::query()->where('reverses_entry_id', $entry->id)->sole();
    expect($reversal->isPosted())->toBeFalse()
        ->and($reversal->lines->firstWhere('account_id', $this->bank->id)->credit_cents)->toBe(10000)
        ->and($entry->fresh()->getRawOriginal())->toBe($before['headers'][0])
        ->and($entry->fresh('lines')->lines->map->getRawOriginal()->all())->toBe($before['lines']);

    app(JournalPoster::class)->post($reversal);
    expect($entry->fresh()->reversed_by_entry_id)->toBe($reversal->id)
        ->and($entry->fresh()->isVoided())->toBeFalse()
        ->and($this->bank->fresh()->balance_cents)->toBe(0);
});
