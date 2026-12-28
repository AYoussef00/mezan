<?php

use App\Actions\Accounting\DeleteDraftJournalEntry;
use App\Actions\Accounting\SaveJournalEntry;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $this->file = UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf');

    $this->newEntryForm = fn () => Livewire::test('pages::journal.form', ['company' => $this->company])
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.debit', '100.00')
        ->set('lines.1.account_id', $this->bank->id)
        ->set('lines.1.credit', '100.00');

    $this->makeDraft = fn (): JournalEntry => app(SaveJournalEntry::class)->handle([
        'entry_date' => now()->toDateString(),
        'lines' => [
            ['account_id' => $this->expense->id, 'debit_cents' => 10000, 'credit_cents' => 0],
            ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 10000],
        ],
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('attaches staged files to a new entry when it is saved or posted', function (string $action, bool $posted) {
    ($this->newEntryForm)()
        ->assertSeeHtml('data-test="journal-attachments"')
        ->set('newAttachments', [$this->file])
        ->call($action)
        ->assertHasNoErrors();

    $entry = JournalEntry::query()->sole();
    $attachment = $entry->attachments()->sole();

    expect($entry->isPosted())->toBe($posted)
        ->and($attachment->original_filename)->toBe('receipt.pdf')
        ->and($attachment->uploaded_by_id)->toBe($this->user->id);

    Storage::disk('local')->assertExists($attachment->path);
})->with([
    'draft' => ['saveDraft', false],
    'posted' => ['postEntry', true],
]);

it('rejects an oversized file without saving the entry', function () {
    ($this->newEntryForm)()
        ->set('newAttachments', [UploadedFile::fake()->create('huge.pdf', 11 * 1024, 'application/pdf')])
        ->call('saveDraft')
        ->assertHasErrors('newAttachments.0');

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0);
});

it('uploads and removes files while editing a draft', function () {
    $draft = ($this->makeDraft)();

    $page = Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $draft])
        ->set('newAttachments', [$this->file])
        ->call('uploadAttachments')
        ->assertHasNoErrors()
        ->assertSee('receipt.pdf');

    $attachment = $draft->attachments()->sole();

    $page->call('removeAttachment', $attachment->id);

    expect($draft->attachments()->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->path);
});

it('shows and accepts files on a posted entry', function () {
    $posted = app(JournalPoster::class)->post(($this->makeDraft)())->fresh();

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $posted])
        ->set('newAttachments', [$this->file])
        ->call('uploadAttachments')
        ->assertHasNoErrors()
        ->assertSee('receipt.pdf');

    expect($posted->attachments()->count())->toBe(1);
});

it('leaves the files of a source-linked entry to its document', function () {
    $draft = ($this->makeDraft)();
    $deposit = Deposit::create([
        'bank_account_id' => $this->bank->id,
        'deposit_no' => 'DEP-1',
        'deposit_date' => now()->toDateString(),
    ]);
    $draft->update(['source_type' => Deposit::class, 'source_id' => $deposit->id]);

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $draft->fresh()])
        ->assertDontSeeHtml('data-test="journal-attachments"')
        ->set('newAttachments', [$this->file])
        ->call('uploadAttachments')
        ->assertForbidden();
});

it('deletes the files along with a draft', function () {
    ($this->newEntryForm)()->set('newAttachments', [$this->file])->call('saveDraft')->assertHasNoErrors();

    $path = Attachment::query()->sole()->path;

    app(DeleteDraftJournalEntry::class)->handle(JournalEntry::query()->sole());

    expect(Attachment::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

it('links the entry from the attachment index', function () {
    ($this->newEntryForm)()->set('newAttachments', [$this->file])->call('saveDraft')->assertHasNoErrors();

    $entry = JournalEntry::query()->sole();

    Livewire::test('pages::documents.attached-index', ['company' => $this->company])
        ->assertSee($entry->entry_no)
        ->assertSeeHtml(route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]));
});
