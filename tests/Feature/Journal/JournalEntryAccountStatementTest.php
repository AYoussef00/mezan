<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $this->entry = JournalEntry::create([
        'entry_no' => 'JE-STATEMENT-1',
        'entry_date' => '2026-12-31',
    ]);
    $this->entry->lines()->create(['account_id' => $this->expense->id, 'debit_cents' => 805, 'credit_cents' => 0, 'line_order' => 0]);
    $this->entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 805, 'line_order' => 1]);
    app(JournalPoster::class)->post($this->entry);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('links each account name on a journal entry to that account General Ledger', function () {
    $page = Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $this->entry->fresh('lines')]);

    foreach ([$this->expense, $this->bank] as $account) {
        $url = route('reports.general-ledger', ['company' => $this->company->slug, 'account' => $account->id]);

        $page->assertSeeHtml('data-test="line-account-ledger"')
            ->assertSeeHtml('href="'.$url.'"')
            ->assertDontSee(__('Account statement'));
    }
});

it('does not link account names to the General Ledger when the member cannot open reports', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);
    $this->company->memberships()->where('user_id', $member->id)->firstOrFail()
        ->update(['allowed_sections' => [Section::Accounting->value]]);

    $this->actingAs($member);

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $this->entry->fresh('lines')])
        ->assertDontSeeHtml('data-test="line-account-ledger"')
        ->assertDontSeeHtml('href="'.route('reports.general-ledger', ['company' => $this->company->slug, 'account' => $this->bank->id]).'"');
});
