<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use App\Models\CustomAccountType;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create(['current_company_id' => $this->company->id]);
    $this->user->companies()->attach($this->company->id, ['role' => 'owner']);
    app()->instance('current_company', $this->company);
    $this->actingAs($this->user);
});

it('creates a custom account type and shows it in the tree and account type dropdown', function () {
    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openCreateCustomType')
        ->set('customTypeName', 'Other Expenses')
        ->set('customTypeBaseType', AccountType::Expense->value)
        ->call('saveCustomType')
        ->assertHasNoErrors()
        ->assertSet('showCustomTypeModal', false)
        ->assertSee('Other Expenses');

    $customType = CustomAccountType::query()->where('name', 'Other Expenses')->first();

    expect($customType)->not->toBeNull()
        ->and($customType->base_type)->toBe(AccountType::Expense);
});

it('creates an account under a custom account type and groups it under that type in the tree', function () {
    $customType = CustomAccountType::create([
        'name' => 'المصروفات الأخرى',
        'base_type' => AccountType::Expense->value,
        'sort_order' => 1,
    ]);

    $component = Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('selectType', 'custom:'.$customType->id)
        ->call('addNew')
        ->assertSet('form_type', 'custom:'.$customType->id)
        ->assertSet('form_subtype', AccountSubtype::Expense->value)
        ->set('form_code', '7900')
        ->set('form_name', 'Penalties')
        ->call('save')
        ->assertHasNoErrors();

    $account = Account::query()->where('code', '7900')->firstOrFail();

    expect($account->type)->toBe(AccountType::Expense)
        ->and($account->custom_account_type_id)->toBe($customType->id);

    $tree = $component->instance()->tree();
    $customBranch = collect($tree)->firstWhere('type', 'custom:'.$customType->id);

    expect($customBranch)->not->toBeNull()
        ->and(collect($customBranch['children'])->pluck('id'))->toContain($account->id);
});

it('renames a custom account type and refuses deleting one that still has accounts', function () {
    $customType = CustomAccountType::create([
        'name' => 'Special Costs',
        'base_type' => AccountType::Expense->value,
        'sort_order' => 1,
    ]);

    $account = Account::create([
        'code' => '7910',
        'name' => 'Fines',
        'type' => AccountType::Expense->value,
        'custom_account_type_id' => $customType->id,
        'subtype' => AccountSubtype::Expense->value,
        'normal_balance' => 'debit',
    ]);

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEditCustomType', $customType->id)
        ->set('customTypeName', 'Extraordinary Expenses')
        ->call('saveCustomType')
        ->assertHasNoErrors()
        ->call('deleteCustomType', $customType->id);

    expect($customType->fresh()->name)->toBe('Extraordinary Expenses');

    $account->delete();

    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('deleteCustomType', $customType->id);

    expect(CustomAccountType::find($customType->id))->toBeNull();
});
