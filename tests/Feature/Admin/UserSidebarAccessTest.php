<?php

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Support\Navigation\SidebarNavCatalog;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['site_admin' => true]);
    $this->target = User::factory()->create(['site_admin' => false]);
    $this->company = Company::factory()->create(['features_hr' => true]);
    $this->company->members()->attach($this->target, ['role' => CompanyRole::Owner->value]);
});

it('lets a site admin restrict sidebar sections for a company member', function () {
    $this->actingAs($this->admin);

    Livewire::test('pages::admin.users')
        ->call('openSidebarAccess', $this->target->id)
        ->set('sidebarCompanyId', (string) $this->company->id)
        ->set('sidebarRestrict', true)
        ->set('sidebarSections', [Section::Customers->value, Section::Hr->value])
        ->call('saveSidebarAccess')
        ->assertHasNoErrors();

    $membership = Membership::query()
        ->where('company_id', $this->company->id)
        ->where('user_id', $this->target->id)
        ->firstOrFail();

    expect($membership->allowed_sections)->toBe([Section::Customers->value, Section::Hr->value])
        ->and($this->target->canAccessSection($this->company, Section::Customers))->toBeTrue()
        ->and($this->target->canAccessSection($this->company, Section::Hr))->toBeTrue()
        ->and($this->target->canAccessSection($this->company, Section::Banking))->toBeFalse();
});

it('clears the allowlist when restriction is turned off', function () {
    Membership::query()
        ->where('company_id', $this->company->id)
        ->where('user_id', $this->target->id)
        ->update(['allowed_sections' => [Section::Banking->value]]);

    $this->actingAs($this->admin);

    Livewire::test('pages::admin.users')
        ->call('openSidebarAccess', $this->target->id)
        ->set('sidebarCompanyId', (string) $this->company->id)
        ->set('sidebarRestrict', false)
        ->call('saveSidebarAccess')
        ->assertHasNoErrors();

    expect($this->target->fresh()->canAccessSection($this->company, Section::Settings))->toBeTrue();
});

it('shows the Human Resources sidebar group when HR is enabled and allowed', function () {
    $keys = SidebarNavCatalog::flattenKeys($this->company, $this->target);

    expect($keys)->toHaveKey('hr')
        ->and($keys['hr'])->toBe(__('Human Resources'))
        ->and($keys)->toHaveKey('hr.employees')
        ->and($keys)->toHaveKey('hr.custody_items')
        ->and($keys)->toHaveKey('hr.attendance');
});

it('hides the Human Resources group when the section allowlist excludes it', function () {
    Membership::query()
        ->where('company_id', $this->company->id)
        ->where('user_id', $this->target->id)
        ->update(['allowed_sections' => [Section::Customers->value]]);

    $keys = SidebarNavCatalog::flattenKeys($this->company->fresh(), $this->target->fresh());

    expect($keys)->not->toHaveKey('hr')
        ->and($keys)->not->toHaveKey('hr.overview');
});
