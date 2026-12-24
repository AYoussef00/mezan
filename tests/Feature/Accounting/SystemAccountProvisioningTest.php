<?php

use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Services\Accounting\OpeningBalanceAccountResolver;
use App\Services\Posting\ControlAccountResolver;
use Livewire\Livewire;

function companyWithEmptyChart(Country $country = Country::SaudiArabia): Company
{
    $company = Company::factory()->forCountry($country)->make();
    $company->pendingChartAccounts = [];
    $company->save();

    return $company;
}

afterEach(fn () => app()->forgetInstance('current_company'));

it('creates a company with an empty chart but keeps its tax codes', function () {
    $company = companyWithEmptyChart();

    expect(Account::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(0);

    $agency = TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->first();

    expect($agency)->not->toBeNull()
        ->and($agency->payable_account_id)->toBeNull()
        ->and(TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBeGreaterThan(0);
});

it('creates a required control account the first time posting needs it', function () {
    $company = companyWithEmptyChart();
    app()->instance('current_company', $company);

    $ar = app(ControlAccountResolver::class)->resolve($company, AccountSubtype::AccountsReceivable);

    expect($ar->is_system)->toBeTrue()
        ->and($ar->code)->toBe('1100')
        ->and($ar->subtype)->toBe(AccountSubtype::AccountsReceivable);

    expect(app(ControlAccountResolver::class)->resolve($company, AccountSubtype::AccountsReceivable)->id)->toBe($ar->id);
});

it('attaches a VAT payable account to the tax agency on its first posting', function () {
    $company = companyWithEmptyChart();
    app()->instance('current_company', $company);

    $agency = TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->first();
    $accountId = $agency->payableAccountIdForPosting();

    $account = Account::find($accountId);

    expect($account->subtype)->toBe(AccountSubtype::TaxPayable)
        ->and($account->is_system)->toBeTrue()
        ->and($agency->fresh()->payable_account_id)->toBe($accountId);
});

it('creates the opening balance equity account when it is missing', function () {
    $company = companyWithEmptyChart();
    app()->instance('current_company', $company);

    $obe = app(OpeningBalanceAccountResolver::class)->resolveOrFail($company->id);

    expect($obe->subtype)->toBe(AccountSubtype::Equity)
        ->and($obe->name)->toBeIn(Account::OPENING_BALANCE_NAMES);
});

it('does not take a code the company reused for its own account', function () {
    $company = companyWithEmptyChart();
    app()->instance('current_company', $company);

    Account::create([
        'code' => '1100',
        'name' => 'Cash on hand',
        'type' => AccountSubtype::Bank->type(),
        'subtype' => AccountSubtype::Bank,
        'normal_balance' => AccountSubtype::Bank->type()->normalBalance(),
    ]);

    $ar = app(ControlAccountResolver::class)->resolve($company, AccountSubtype::AccountsReceivable);

    expect($ar->code)->toBe('1101');
});

it('lets the company delete an unused system account and reuse its code', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $ar = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->where('is_system', true)->first();

    Livewire::test('pages::accounts.index', ['company' => $company])
        ->call('openEdit', $ar->id)
        ->call('deleteAccount');

    expect(Account::find($ar->id))->toBeNull();

    Livewire::test('pages::accounts.index', ['company' => $company])
        ->call('openCreate')
        ->set('form_code', $ar->code)
        ->set('form_name', 'My receivables')
        ->set('form_subtype', AccountSubtype::CurrentAsset->value)
        ->call('save')
        ->assertHasNoErrors();

    $recreated = app(ControlAccountResolver::class)->resolve($company, AccountSubtype::AccountsReceivable);

    expect($recreated->id)->not->toBe($ar->id)
        ->and($recreated->is_system)->toBeTrue();
});

it('detaches a deleted tax payable account from its agency', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $agency = TaxAgency::query()->whereNotNull('payable_account_id')->first();
    $payable = Account::find($agency->payable_account_id);

    Livewire::test('pages::accounts.index', ['company' => $company])
        ->call('openEdit', $payable->id)
        ->call('deleteAccount');

    expect($agency->fresh()->payable_account_id)->toBeNull();

    $replacement = $agency->fresh()->payableAccountIdForPosting();

    expect($replacement)->not->toBe($payable->id)
        ->and(Account::find($replacement)->subtype)->toBe(AccountSubtype::TaxPayable);
});
