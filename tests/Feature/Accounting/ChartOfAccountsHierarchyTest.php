<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Posting\JournalPoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function makeAccount(string $code, string $name, AccountSubtype $subtype, array $overrides = []): Account
{
    return Account::create(array_merge([
        'code' => $code,
        'name' => $name,
        'subtype' => $subtype,
        'type' => $subtype->type(),
        'normal_balance' => $subtype->type()->normalBalance(),
    ], $overrides));
}

function postHierarchyEntry(Company $company, array $lines, string $date = '2026-06-01'): JournalEntry
{
    $entry = JournalEntry::create(['entry_no' => 'JE-'.uniqid(), 'entry_date' => $date]);

    foreach ($lines as $i => [$accountId, $debit, $credit]) {
        $entry->lines()->create([
            'account_id' => $accountId,
            'debit_cents' => $debit,
            'credit_cents' => $credit,
            'line_order' => $i,
        ]);
    }

    return app(JournalPoster::class)->post($entry);
}

it('renders children indented directly beneath their parent, before later roots', function () {
    $parent = makeAccount('1700', 'Vehicles Fleet', AccountSubtype::FixedAsset);
    makeAccount('1790', 'Fleet Trailers', AccountSubtype::FixedAsset, ['parent_id' => $parent->id]);
    makeAccount('1750', 'Standalone Machinery', AccountSubtype::FixedAsset);

    // Tree order: parent (1700), its child (1790), then the next root (1750)
    // would sort between them by raw code — the child still wins its spot.
    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->assertSeeInOrder(['Vehicles Fleet', 'Fleet Trailers', 'Standalone Machinery']);
});

/**
 * account id => depth below its type root, for every node in the page's tree.
 *
 * @param  list<array<string, mixed>>  $roots
 * @return array<int, int>
 */
function treeDepths(array $roots): array
{
    $depths = [];
    $walk = function (array $nodes, int $depth) use (&$walk, &$depths): void {
        foreach ($nodes as $node) {
            $depths[$node['id']] = $depth;
            $walk($node['children'], $depth + 1);
        }
    };

    foreach ($roots as $root) {
        $walk($root['children'], 0);
    }

    return $depths;
}

it('walks grandchildren at increasing depth', function () {
    $parent = makeAccount('1700', 'Vehicles Fleet', AccountSubtype::FixedAsset);
    $child = makeAccount('1710', 'Fleet Vans', AccountSubtype::FixedAsset, ['parent_id' => $parent->id]);
    $grandchild = makeAccount('1711', 'Fleet Van Tooling', AccountSubtype::FixedAsset, ['parent_id' => $child->id]);

    $depths = treeDepths(Livewire::test('pages::accounts.index', ['company' => $this->company])->instance()->tree);

    expect($depths[$parent->id])->toBe(0)
        ->and($depths[$child->id])->toBe(1)
        ->and($depths[$grandchild->id])->toBe(2);
});

it('makes an account with a sub-account a main account', function () {
    $parent = makeAccount('1700', 'Vehicles Fleet', AccountSubtype::FixedAsset);

    expect($parent->fresh()->is_group)->toBeFalse();

    makeAccount('1710', 'Fleet Vans', AccountSubtype::FixedAsset, ['parent_id' => $parent->id]);

    expect($parent->fresh()->is_group)->toBeTrue();
});

it('refuses to post a journal line to a parent account', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $parent = makeAccount('1050', 'Cash Floats', AccountSubtype::Bank);
    makeAccount('1060', 'Register Float', AccountSubtype::Bank, ['parent_id' => $parent->id]);

    expect(fn () => postHierarchyEntry($this->company, [
        [$parent->id, 2000, 0],
        [$income->id, 0, 2000],
    ]))->toThrow(\App\Exceptions\Posting\PostingValidationException::class);
});

it('rolls up a parent balance including posted activity on visible descendants', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $parent = makeAccount('1050', 'Cash Floats', AccountSubtype::Bank);
    $child = makeAccount('1060', 'Register Float', AccountSubtype::Bank, ['parent_id' => $parent->id]);

    postHierarchyEntry($this->company, [
        [$child->id, 7000, 0],
        [$income->id, 0, 7000],
    ]);

    // A main account shows its own balance and the total with its sub-accounts.
    $component = Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEdit', $parent->id);

    expect($component->instance()->selectedBalance)->toBe(['own' => 0, 'total' => 7000]);

    $component
        ->assertSeeHtml('data-test="account-rollup-balance"')
        ->assertSee('70.00')
        ->assertSee('incl. sub-accounts');

    // A sub-account has no total line.
    $component->call('openEdit', $child->id);

    expect($component->instance()->selectedBalance)->toBe(['own' => 7000, 'total' => null]);
    $component->assertDontSeeHtml('data-test="account-rollup-balance"');
});

it('keeps only matches and the main accounts above them while searching', function () {
    $parent = makeAccount('1050', 'Cash Floats', AccountSubtype::Bank);
    $child = makeAccount('1060', 'Register Float', AccountSubtype::Bank, ['parent_id' => $parent->id]);
    $other = makeAccount('1070', 'Petty Tin', AccountSubtype::Bank);

    $depths = treeDepths(Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->set('search', 'Register')
        ->instance()
        ->tree);

    expect($depths)->toBe([$parent->id => 0, $child->id => 1])
        ->and($depths)->not->toHaveKey($other->id);
});

it('surfaces the child of a hidden inactive parent as a root', function () {
    $parent = makeAccount('1050', 'Cash Floats', AccountSubtype::Bank, ['is_active' => false]);
    $child = makeAccount('1060', 'Register Float', AccountSubtype::Bank, ['parent_id' => $parent->id]);

    $component = Livewire::test('pages::accounts.index', ['company' => $this->company]);

    $depths = treeDepths($component->instance()->tree);

    expect($depths)->not->toHaveKey($parent->id);
    expect($depths[$child->id])->toBe(0);

    $component->assertSee('Register Float');
});

it('adds a sub-account under the selected main account with the next code', function () {
    $parent = makeAccount('1700', 'Vehicles Fleet', AccountSubtype::FixedAsset);
    makeAccount('1710', 'Fleet Vans', AccountSubtype::FixedAsset, ['parent_id' => $parent->id]);

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEdit', $parent->id)
        ->call('addNew')
        ->assertSet('editingId', null)
        ->assertSet('form_parent_id', $parent->id)
        ->assertSet('form_subtype', AccountSubtype::FixedAsset->value)
        ->assertSet('form_type', 'asset')
        ->assertSet('form_code', '1711')
        ->set('form_name', 'Fleet Trucks')
        ->call('save')
        ->assertHasNoErrors();

    expect(Account::query()->where('code', '1711')->value('parent_id'))->toBe($parent->id);
});

it('starts a first sub-account code from the parent code', function () {
    $parent = makeAccount('17', 'Vehicles', AccountSubtype::FixedAsset, ['is_group' => true]);

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('addChild', $parent->id)
        ->assertSet('form_code', '1701');
});

it('refuses to post to a main account even before it has sub-accounts', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $main = makeAccount('1050', 'Cash Floats', AccountSubtype::Bank, ['is_group' => true]);

    expect(fn () => postHierarchyEntry($this->company, [
        [$main->id, 2000, 0],
        [$income->id, 0, 2000],
    ]))->toThrow(\App\Exceptions\Posting\LineNotPostableException::class);
});

it('refuses to post to a frozen account but still voids its history', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $bank = makeAccount('1050', 'Old Float', AccountSubtype::Bank);

    $entry = postHierarchyEntry($this->company, [
        [$bank->id, 2000, 0],
        [$income->id, 0, 2000],
    ]);

    $bank->update(['is_frozen' => true]);

    expect(fn () => postHierarchyEntry($this->company, [
        [$bank->id, 500, 0],
        [$income->id, 0, 500],
    ]))->toThrow(\App\Exceptions\Posting\LineNotPostableException::class);

    app(JournalPoster::class)->void($entry);

    expect($bank->fresh()->balance_cents)->toBe(0);
});

it('will not turn an account with transactions into a main account', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $bank = makeAccount('1050', 'Busy Float', AccountSubtype::Bank);

    postHierarchyEntry($this->company, [
        [$bank->id, 2000, 0],
        [$income->id, 0, 2000],
    ]);

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEdit', $bank->id)
        ->set('form_is_group', true)
        ->call('save')
        ->assertHasErrors('form_is_group');

    expect($bank->fresh()->is_group)->toBeFalse();
});

it('deletes an unused account but not one with transactions', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $unused = makeAccount('1050', 'Spare', AccountSubtype::Bank);
    $used = makeAccount('1060', 'Busy', AccountSubtype::Bank);

    postHierarchyEntry($this->company, [
        [$used->id, 2000, 0],
        [$income->id, 0, 2000],
    ]);

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEdit', $unused->id)
        ->call('deleteAccount')
        ->assertSet('editingId', null)
        ->call('openEdit', $used->id)
        ->call('deleteAccount')
        ->assertDispatched('toast-show');

    expect(Account::query()->find($unused->id))->toBeNull()
        ->and(Account::query()->find($used->id))->not->toBeNull();
});
