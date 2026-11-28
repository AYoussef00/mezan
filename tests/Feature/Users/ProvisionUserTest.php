<?php

use App\Enums\CompanyRole;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->siteAdmin()->create(['email' => 'admin@example.com']);
    $this->company = $this->admin->currentCompany;
    $this->actingAs($this->admin);
});

it('shows Users in the company sidebar for a site admin', function () {
    $this->get(route('dashboard', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('data-test="sidebar-users"', false);
});

it('hides Users from non-site-admin members', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    $this->actingAs($member)
        ->get(route('dashboard', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-users"', false);
});

it('lets a site admin provision a user without a company', function () {
    Livewire::test('pages::users.index', ['company' => $this->company])
        ->set('name', 'New Owner')
        ->set('email', 'owner@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('createUser')
        ->assertHasNoErrors();

    $user = User::where('email', 'owner@example.com')->firstOrFail();

    expect($user->name)->toBe('New Owner')
        ->and($user->companies()->count())->toBe(0)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->site_admin)->toBeFalse();
});

it('sends a provisioned user to company setup on login', function () {
    Livewire::test('pages::users.index', ['company' => $this->company])
        ->set('name', 'Setup User')
        ->set('email', 'setup@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('createUser')
        ->assertHasNoErrors();

    auth()->logout();

    $this->post(route('login.store'), [
        'email' => 'setup@example.com',
        'password' => 'password',
    ])->assertRedirect(route('welcome.create-company', absolute: false));
});

it('blocks non-site-admins from the users page', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($member)
        ->get(route('users.index', ['company' => $this->company->slug]))
        ->assertNotFound();
});
