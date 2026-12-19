<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CompanyRole;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OpeningBalanceState;
use App\Models\User;
use App\Services\OpeningBalances\OpeningBalanceJournalSynchronizer;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;

/*
 * journal_lines carry no company_id: a line belongs to an organization only
 * through its entry. So the ledger itself refuses a line on another
 * organization's account when saving drafts, posting documents or finalizing
 * opening balances. Posted lines cannot be replaced.
 */

beforeEach(function () {
    app()->forgetInstance('current_company');
    $this->other = Company::factory()->create();
    $this->otherIncome = Account::withoutGlobalScopes()
        ->where('company_id', $this->other->id)
        ->where('type', AccountType::Income->value)
        ->orderBy('code')
        ->firstOrFail();

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);
    $this->actingAs($this->user);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('type', AccountType::Income->value)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('refuses to post an entry with a line on another organization\'s account', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-X1', 'entry_date' => '2026-06-15']);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 50_000, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $this->otherIncome->id, 'debit_cents' => 0, 'credit_cents' => 50_000, 'line_order' => 1]);

    expect(fn () => app(JournalPoster::class)->post($entry->fresh()))
        ->toThrow(PostingValidationException::class, 'A line uses an account that belongs to another organization.');

    expect($entry->fresh()->isPosted())->toBeFalse()
        ->and(JournalLine::query()->where('account_id', $this->otherIncome->id)->where('is_posted', true)->count())->toBe(0)
        ->and((int) $this->otherIncome->fresh()->balance_cents)->toBe(0);
});

it('refuses to save journal lines on another organization\'s account', function () {
    $save = fn (?JournalEntry $entry = null) => app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-06-15',
        'lines' => [
            ['account_id' => $this->bank->id, 'debit_cents' => 50_000, 'credit_cents' => 0],
            ['account_id' => $this->otherIncome->id, 'debit_cents' => 0, 'credit_cents' => 50_000],
        ],
    ], $entry);

    expect(fn () => $save())->toThrow(PostingValidationException::class);
    expect(JournalEntry::query()->count())->toBe(0);

    $draft = app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-06-15',
        'lines' => [
            ['account_id' => $this->bank->id, 'debit_cents' => 50_000, 'credit_cents' => 0],
            ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 50_000],
        ],
    ]);
    expect(fn () => $save($draft))->toThrow(PostingValidationException::class);
    expect($draft->fresh()->lines->pluck('account_id')->all())->toBe([$this->bank->id, $this->income->id]);

    $posted = app(JournalPoster::class)->post($draft->fresh());
    $before = $posted->lines->map->getRawOriginal()->all();
    expect(fn () => $save($posted))->toThrow(PostedRecordLockedException::class);
    expect($posted->fresh()->lines->map->getRawOriginal()->all())->toBe($before)
        ->and((int) $this->otherIncome->fresh()->balance_cents)->toBe(0);
});

it('rejects a cross-company invoice line before posting and locks the corrected posting', function () {
    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $invoice = Invoice::create(['contact_id' => $customer->id, 'invoice_no' => 'INV-X1', 'invoice_date' => '2026-06-01', 'due_date' => '2026-06-30']);
    $line = $invoice->lines()->create([
        'account_id' => $this->otherIncome->id, 'description' => 'Service', 'quantity' => '1',
        'unit_price_cents' => 40_000, 'line_subtotal_cents' => 40_000, 'line_tax_cents' => 0,
        'line_total_cents' => 40_000, 'line_order' => 0,
    ]);
    $poster = app(InvoicePoster::class);
    expect(fn () => $poster->post($invoice->fresh()))->toThrow(PostingValidationException::class);
    expect($invoice->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(0);

    $line->update(['account_id' => $this->income->id]);
    $entry = $poster->post($invoice->fresh());
    $before = $entry->lines->map->getRawOriginal()->all();

    expect(fn () => $line->update(['account_id' => $this->otherIncome->id]))->toThrow(PostedRecordLockedException::class);
    expect(fn () => $poster->repost($invoice->fresh()))->toThrow(PostedRecordLockedException::class);

    expect($line->fresh()->account_id)->toBe($this->income->id)
        ->and($entry->fresh()->lines->map->getRawOriginal()->all())->toBe($before)
        ->and(JournalLine::query()->where('account_id', $this->otherIncome->id)->count())->toBe(0)
        ->and((int) $this->otherIncome->fresh()->balance_cents)->toBe(0);
});

it('refuses to finalize balanced opening targets on another organization’s account', function () {
    $state = OpeningBalanceState::create(['company_id' => $this->company->id, 'as_of_date' => '2026-06-15']);
    $state->rows()->createMany([
        ['account_id' => $this->bank->id, 'debit_cents' => 50_000, 'credit_cents' => 0],
        ['account_id' => $this->otherIncome->id, 'debit_cents' => 0, 'credit_cents' => 50_000],
    ]);

    expect(fn () => app(OpeningBalanceJournalSynchronizer::class)->finalize($state))
        ->toThrow(RuntimeException::class, 'invalid account');
    expect($state->fresh()->isFinalized())->toBeFalse()
        ->and($this->company->fresh()->lock_date)->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and((int) $this->otherIncome->fresh()->balance_cents)->toBe(0);
});
