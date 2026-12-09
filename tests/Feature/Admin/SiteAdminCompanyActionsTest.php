<?php

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Models\Company;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->company = Company::factory()->create([
        'name' => 'Override Inc',
        'address_country' => Country::Canada->value,
    ]);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
});

it('blocks non-admins from the company detail page', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::admin.company-show', ['company' => $this->company])
        ->assertStatus(404);
});
