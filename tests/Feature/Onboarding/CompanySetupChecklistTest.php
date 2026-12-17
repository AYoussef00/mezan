<?php

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\OrganizationType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\User;
use App\Support\Onboarding\CompanySetupChecklist;

it('scores an empty company near zero and lists missing profile fields', function () {
    $company = Company::factory()->forCountry(Country::Canada)->create([
        'legal_name' => null,
        'address_line1' => null,
        'address_city' => null,
        'phone' => null,
        'email' => null,
        'tax_number' => null,
        'organization_type' => null,
        'logo_path' => null,
        'document_logo_path' => null,
    ]);

    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    $snapshot = CompanySetupChecklist::for($company)->snapshot();

    expect($snapshot['percent'])->toBe(0)
        ->and($snapshot['completed'])->toBe(0)
        ->and($snapshot['total'])->toBe(10)
        ->and(collect($snapshot['missing'])->pluck('key')->all())
        ->toContain('legal_name', 'address', 'phone', 'email', 'tax_number', 'organization_type', 'logo', 'items', 'customers', 'team');
});

it('reaches 100 percent when every checklist item is satisfied', function () {
    $company = Company::factory()->forCountry(Country::Canada)->create([
        'legal_name' => 'Acme Ltd',
        'address_line1' => '1 Main St',
        'address_city' => 'Toronto',
        'phone' => '+1 416 555 0100',
        'email' => 'hello@acme.test',
        'tax_number' => '123456789RT0001',
        'organization_type' => OrganizationType::Corporation,
        'document_logo_path' => 'logos/acme.png',
    ]);

    $owner = User::factory()->create();
    $colleague = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $company->members()->attach($colleague, ['role' => CompanyRole::Admin->value]);

    Item::factory()->create(['company_id' => $company->id]);
    Contact::factory()->create([
        'company_id' => $company->id,
        'is_customer' => true,
    ]);

    $snapshot = CompanySetupChecklist::for($company)->snapshot();

    expect($snapshot['percent'])->toBe(100)
        ->and($snapshot['missing'])->toBe([])
        ->and($snapshot['completed'])->toBe($snapshot['total']);
});

it('includes commercial registration and zatca for saudi companies', function () {
    $company = Company::factory()->forCountry(Country::SaudiArabia)->create([
        'company_registration_number' => null,
    ]);

    $keys = collect(CompanySetupChecklist::for($company)->items())->pluck('key');

    expect($keys)->toContain('company_registration_number', 'zatca');
});

it('honours in-form overrides before save', function () {
    $company = Company::factory()->forCountry(Country::Canada)->create([
        'legal_name' => null,
        'phone' => null,
    ]);

    $doneWithout = collect(CompanySetupChecklist::for($company)->items())
        ->firstWhere('key', 'legal_name')['done'];

    $doneWith = collect(CompanySetupChecklist::for($company, [
        'legal_name' => 'Draft Legal Name',
    ])->items())->firstWhere('key', 'legal_name')['done'];

    expect($doneWithout)->toBeFalse()
        ->and($doneWith)->toBeTrue();
});
