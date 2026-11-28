<?php

use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\TaxAgency;
use App\Models\TaxCode;

test('a Canadian company is seeded with the GST/HST chart and CRA tax codes', function () {
    $company = Company::factory()->forCountry(Country::Canada)->create();

    $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name', 'code');
    expect($accounts['1000'])->toBe('Chequing');
    expect($accounts['2200'])->toBe('GST/HST Payable');
    expect($accounts['2210'])->toBe('PST Payable');
    expect($accounts['2700'])->toBe('Bank Loan');

    $agencies = TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($agencies)->toContain('Canada Revenue Agency');

    $codes = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->pluck('code');
    expect($codes)->toContain('GST');
    expect($codes)->toContain('HST-ON');

    $methods = PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($methods)->toContain('Cheque');
    expect($methods)->toContain('E-transfer');
});

test('a US company is seeded with the Sales Tax chart and no Canadian-only accounts', function () {
    $company = Company::factory()->forCountry(Country::UnitedStates)->create();

    $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name', 'code');
    expect($accounts['1000'])->toBe('Checking');
    expect($accounts['2200'])->toBe('Sales Tax Payable');
    expect($accounts->has('2210'))->toBeFalse();
    expect($accounts['2700'])->toBe('Bank Loan');

    $codes = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->pluck('code');
    expect($codes)->not->toContain('GST');

    $methods = PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($methods)->toContain('Check');
    expect($methods)->toContain('ACH');
    expect($methods)->not->toContain('Cheque');
});

test('a UK company is seeded with the VAT chart and HMRC tax codes', function () {
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create();

    $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name', 'code');
    expect($accounts['1000'])->toBe('Current Account');
    expect($accounts['2200'])->toBe('VAT Payable');
    expect($accounts->has('2210'))->toBeFalse();
    expect($accounts['2700'])->toBe('Bank Loan');

    $agencies = TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($agencies)->toContain('HM Revenue & Customs');

    $codes = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->pluck('code');
    expect($codes)->toContain('VAT');
    expect($codes)->toContain('VAT-R');
    expect($codes)->toContain('ZR');
    expect($codes)->toContain('EX');
    expect($codes)->not->toContain('GST');

    $methods = PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($methods)->toContain('Cheque');
    expect($methods)->toContain('BACS');
    expect($methods)->toContain('Faster Payments');
    expect($methods)->toContain('Direct Debit');
});

test('a Saudi company is seeded with VAT Payable, ZATCA, and 15% VAT codes', function () {
    $company = Company::factory()->forCountry(Country::SaudiArabia)->create();

    expect($company->currency_code)->toBe('SAR');

    $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name', 'code');
    expect($accounts['1000'])->toBe('Bank Account');
    expect($accounts['2200'])->toBe('VAT Payable');
    expect($accounts->has('2210'))->toBeFalse();

    $agencies = TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($agencies)->toContain('Zakat, Tax and Customs Authority');

    $codes = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->get()->keyBy('code');
    expect($codes)->toHaveKey('VAT')
        ->and($codes['VAT']->name)->toBe('Standard VAT (15%)')
        ->and((int) $codes['VAT']->rate_basis_points)->toBe(1500)
        ->and($codes)->toHaveKey('ZR')
        ->and($codes)->toHaveKey('EX')
        ->and($codes)->not->toHaveKey('GST')
        ->and($codes)->not->toHaveKey('VAT-R');

    $methods = PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name');
    expect($methods)->toContain('Cheque')
        ->and($methods)->toContain('mada')
        ->and($methods)->toContain('Bank transfer');
});
