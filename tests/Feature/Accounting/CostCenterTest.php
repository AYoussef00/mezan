<?php

use App\Enums\AccountSubtype;
use App\Exceptions\Posting\LineNotPostableException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\JournalEntry;
use App\Services\Posting\JournalPoster;
use App\Support\Accounting\TreeCode;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->where('is_system', false)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function postCostCenterEntry(array $lines): JournalEntry
{
    $entry = JournalEntry::create(['entry_no' => 'JE-'.uniqid(), 'entry_date' => '2026-06-01']);

    foreach ($lines as $i => $line) {
        $entry->lines()->create($line + ['line_order' => $i]);
    }

    return app(JournalPoster::class)->post($entry);
}

it('suggests tree codes', function (?string $parent, array $siblings, array $taken, string $expected) {
    expect(TreeCode::next($parent, $siblings, fn (string $code) => in_array($code, $taken, true)))->toBe($expected);
})->with([
    'first child extends the parent' => ['01', [], [], '0101'],
    'continues the siblings' => ['01', ['0101', '0102'], ['0101', '0102'], '0103'],
    'keeps the width' => [null, ['1000', '1010'], ['1000', '1010'], '1011'],
    'skips taken codes' => ['01', [], ['0101', '0102'], '0103'],
    'first root' => [null, [], [], '1'],
]);

it('builds a cost-center tree from the page, promoting a parent to a main center', function () {
    $page = Livewire::test('pages::accounts.cost-centers', ['company' => $this->company])
        ->assertSet('form_code', '1')
        ->set('form_name', 'Branches')
        ->call('save')
        ->assertHasNoErrors();

    $branches = CostCenter::query()->where('code', '1')->sole();

    $page->call('addChild', $branches->id)
        ->assertSet('form_parent_id', $branches->id)
        ->assertSet('form_code', '101')
        ->set('form_name', 'Riyadh branch')
        ->call('save')
        ->assertHasNoErrors();

    expect($branches->fresh()->is_group)->toBeTrue()
        ->and(CostCenter::query()->where('code', '101')->value('parent_id'))->toBe($branches->id);
});

it('fills a line from the account default cost center and requires one', function () {
    $center = CostCenter::create(['code' => '101', 'name' => 'Riyadh branch']);

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEdit', $this->expense->id)
        ->set('form_requires_cost_center', true)
        ->call('save')
        ->assertHasErrors('form_default_cost_center_id')
        ->set('form_default_cost_center_id', $center->id)
        ->call('save')
        ->assertHasNoErrors();

    $entry = postCostCenterEntry([
        ['account_id' => $this->expense->id, 'debit_cents' => 1000, 'credit_cents' => 0],
        ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 1000],
    ]);

    expect($entry->lines->firstWhere('account_id', $this->expense->id)->cost_center_id)->toBe($center->id)
        ->and($entry->lines->firstWhere('account_id', $this->bank->id)->cost_center_id)->toBeNull();
});

it('refuses a line without a cost center on an account that requires one', function () {
    $this->expense->forceFill(['requires_cost_center' => true])->save();

    expect(fn () => postCostCenterEntry([
        ['account_id' => $this->expense->id, 'debit_cents' => 1000, 'credit_cents' => 0],
        ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 1000],
    ]))->toThrow(LineNotPostableException::class);
});

it('refuses a line charged to a main cost center', function () {
    $main = CostCenter::create(['code' => '1', 'name' => 'Branches', 'is_group' => true]);

    expect(fn () => postCostCenterEntry([
        ['account_id' => $this->expense->id, 'debit_cents' => 1000, 'credit_cents' => 0, 'cost_center_id' => $main->id],
        ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 1000],
    ]))->toThrow(LineNotPostableException::class);
});

it('carries the cost center onto a void', function () {
    $center = CostCenter::create(['code' => '101', 'name' => 'Riyadh branch']);

    $entry = postCostCenterEntry([
        ['account_id' => $this->expense->id, 'debit_cents' => 1000, 'credit_cents' => 0, 'cost_center_id' => $center->id],
        ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 1000],
    ]);

    $reversal = app(JournalPoster::class)->void($entry);

    expect($reversal->lines->firstWhere('account_id', $this->expense->id)->cost_center_id)->toBe($center->id);
});

it('saves a cost center from the journal form', function () {
    $center = CostCenter::create(['code' => '101', 'name' => 'Riyadh branch']);

    Livewire::test('pages::journal.form', ['company' => $this->company])
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.debit', '10.00')
        ->set('lines.0.cost_center_id', $center->id)
        ->set('lines.1.account_id', $this->bank->id)
        ->set('lines.1.credit', '10.00')
        ->call('postEntry')
        ->assertHasNoErrors();

    expect(\App\Models\JournalLine::query()->where('account_id', $this->expense->id)->latest('id')->value('cost_center_id'))->toBe($center->id);
});

it('will not delete a cost center an account defaults to', function () {
    $center = CostCenter::create(['code' => '101', 'name' => 'Riyadh branch']);
    $this->expense->forceFill(['default_cost_center_id' => $center->id])->save();

    Livewire::test('pages::accounts.cost-centers', ['company' => $this->company])
        ->call('select', $center->id)
        ->call('deleteCenter')
        ->assertDispatched('toast-show');

    expect(CostCenter::query()->find($center->id))->not->toBeNull();
});
