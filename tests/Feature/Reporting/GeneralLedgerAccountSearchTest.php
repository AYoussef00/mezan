<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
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
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();

    $entry = JournalEntry::create([
        'entry_no' => 'JE-GL-SEARCH',
        'entry_date' => '2026-06-15',
        'memo' => 'Account search fixture',
    ]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 2500, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 2500, 'line_order' => 1]);
    app(JournalPoster::class)->post($entry);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('renders a typeable account picker that includes each account name', function () {
    $page = Livewire::test('pages::reports.general-ledger', ['company' => $this->company])
        ->assertSeeHtml('data-account-combo')
        ->assertSeeHtml('data-test="gl-account-select"')
        ->assertSeeHtml('data-account-options="glAccounts"');

    $payload = $page->instance()->accountOptions;

    expect(collect($payload)->pluck('name'))->toContain($this->bank->displayName())
        ->and(collect($payload)->pluck('name'))->toContain($this->income->displayName());
});

it('filters the ledger to one account after picking it from the searchable box', function () {
    Livewire::test('pages::reports.general-ledger', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-12-31')
        ->set('accountId', (string) $this->bank->id)
        ->assertSee('Postings for a single account with running balance.')
        ->assertSee('JE-GL-SEARCH')
        ->assertDontSee('All accounts, grouped by journal entry.');
});

it('returns to every account when the searchable box is cleared', function () {
    Livewire::test('pages::reports.general-ledger', ['company' => $this->company])
        ->set('accountId', (string) $this->bank->id)
        ->set('accountId', '')
        ->assertSet('accountId', 'all')
        ->assertSee('All accounts, grouped by journal entry.');
});
