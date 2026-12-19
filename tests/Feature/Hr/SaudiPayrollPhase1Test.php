<?php

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Hr\Actions\CalculatePayRun;
use App\Hr\Actions\FinalizePayRun;
use App\Hr\Actions\SaveContract;
use App\Hr\Actions\SaveEmployeeProfile;
use App\Hr\Actions\SavePayRun;
use App\Hr\Enums\ContractType;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRunLine;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create([
        'features_hr' => true,
        'currency_code' => 'SAR',
        'address_country' => Country::SaudiArabia->value,
    ]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->employee = Contact::create([
        'display_name' => 'Noura Employee',
        'is_employee' => true,
        'is_active' => true,
        'email' => 'noura@example.test',
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('saves saudi identity fields and contract allowances with monthly total', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-SA-1',
        'employment_status' => EmploymentStatus::Active->value,
        'national_id' => '2123456789',
        'id_document_type' => IdDocumentType::Iqama->value,
        'id_expires_on' => '2027-06-01',
        'passport_number' => 'A1234567',
        'passport_expires_on' => '2028-01-01',
        'iban' => 'sa03 8000 0000 6080 1016 7519',
        'bank_name' => 'Al Rajhi Bank',
        'hired_on' => '2026-01-01',
    ]);

    expect($profile->id_document_type)->toBe(IdDocumentType::Iqama)
        ->and($profile->iban)->toBe('SA0380000000608010167519')
        ->and($profile->bank_name)->toBe('Al Rajhi Bank');

    $contract = app(SaveContract::class)->handle([
        'employee_profile_id' => $profile->id,
        'contract_type' => ContractType::FullTime->value,
        'title' => 'Saudi package',
        'starts_on' => '2026-01-01',
        'probation_ends_on' => '2026-04-01',
        'salary_cents' => 800_000,
        'housing_allowance_cents' => 200_000,
        'transport_allowance_cents' => 80_000,
        'other_allowance_cents' => 20_000,
        'currency' => 'SAR',
    ]);

    expect($contract->monthlyTotalCents())->toBe(1_100_000)
        ->and($contract->probation_ends_on?->toDateString())->toBe('2026-04-01');
});

it('calculates a pay run from active contracts and prints a payslip', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-SA-2',
        'employment_status' => EmploymentStatus::Active->value,
        'national_id' => '1098765432',
        'id_document_type' => IdDocumentType::NationalId->value,
        'iban' => 'SA4420000001234567891234',
        'hired_on' => '2026-01-01',
    ]);

    app(SaveContract::class)->handle([
        'employee_profile_id' => $profile->id,
        'contract_type' => ContractType::FullTime->value,
        'starts_on' => '2026-01-01',
        'salary_cents' => 500_000,
        'housing_allowance_cents' => 125_000,
        'transport_allowance_cents' => 50_000,
        'other_allowance_cents' => 0,
        'currency' => 'SAR',
        'is_active' => true,
    ]);

    $outsiderCompany = Company::factory()->create([
        'features_hr' => true,
        'currency_code' => 'SAR',
        'address_country' => Country::SaudiArabia->value,
    ]);
    app()->instance('current_company', $outsiderCompany);
    $outsiderContact = Contact::create([
        'display_name' => 'Other Co Employee',
        'is_employee' => true,
        'is_active' => true,
    ]);
    $outsiderProfile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $outsiderContact->id,
        'employee_number' => 'OTHER-1',
        'employment_status' => EmploymentStatus::Active->value,
        'hired_on' => '2026-01-01',
    ]);
    app(SaveContract::class)->handle([
        'employee_profile_id' => $outsiderProfile->id,
        'contract_type' => ContractType::FullTime->value,
        'starts_on' => '2026-01-01',
        'salary_cents' => 999_000,
        'currency' => 'SAR',
        'is_active' => true,
    ]);

    app()->instance('current_company', $this->company);

    $payRun = app(SavePayRun::class)->handle([
        'period_start' => '2026-03-01',
        'period_end' => '2026-03-31',
        'pay_date' => '2026-03-31',
    ]);

    $payRun = app(CalculatePayRun::class)->handle($payRun);

    expect($payRun->status)->toBe(PayRunStatus::Calculated)
        ->and($payRun->lines)->toHaveCount(1);

    $line = $payRun->lines->first();
    // Hired 2026-01-01, paid 2026-03-31: new-law annuity 9.5% plus SANED 0.75%
    // on basic 5,000 + housing 1,250 = 6,250. Employee share 640.63.
    expect($line->gross_cents)->toBe(675_000)
        ->and($line->employee_gosi_cents)->toBe(64_063)
        ->and($line->net_cents)->toBe(610_937)
        ->and($line->employee_profile_id)->toBe($profile->id);

    $this->get(route('hr.payslips.print', ['company' => $this->company, 'hrPayRunLine' => $line]))
        ->assertOk()
        ->assertSee(__('Payslip'), false)
        ->assertSee('Noura Employee', false)
        ->assertSee('6,750.00', false);

    $payRun = app(FinalizePayRun::class)->handle($payRun);
    expect($payRun->status)->toBe(PayRunStatus::Finalized)
        ->and($payRun->journal_entry_id)->not->toBeNull();

    expect(fn () => app(CalculatePayRun::class)->handle($payRun))
        ->toThrow(ValidationException::class);
});

it('scopes pay run lines to the current company in the UI', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-UI-1',
        'employment_status' => EmploymentStatus::Active->value,
        'id_document_type' => IdDocumentType::NationalId->value,
        'hired_on' => '2026-01-01',
    ]);

    app(SaveContract::class)->handle([
        'employee_profile_id' => $profile->id,
        'contract_type' => ContractType::FullTime->value,
        'starts_on' => '2026-01-01',
        'salary_cents' => 400_000,
        'housing_allowance_cents' => 100_000,
        'currency' => 'SAR',
    ]);

    $payRun = app(SavePayRun::class)->handle([
        'period_start' => '2026-04-01',
        'period_end' => '2026-04-30',
        'pay_date' => '2026-04-30',
    ]);
    $payRun = app(CalculatePayRun::class)->handle($payRun);

    Livewire::test('pages::hr.payroll.show', ['company' => $this->company, 'hrPayRun' => $payRun])
        ->assertSee('Noura Employee')
        ->assertSee('5,000.00')
        ->assertDontSee('Other Co Employee');

    expect(PayRunLine::query()->where('pay_run_id', $payRun->id)->count())->toBe(1);
});
