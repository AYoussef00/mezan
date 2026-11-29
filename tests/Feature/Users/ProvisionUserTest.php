<?php

use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionBillingCycle;
use App\Models\Invoice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->siteAdmin()->create(['email' => 'admin@example.com']);
    $this->company = $this->admin->currentCompany;
    $this->plan = SubscriptionPlan::factory()->create([
        'name' => 'Starter',
        'slug' => 'starter',
        'is_active' => true,
    ]);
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
        ->set('subscription_plan_id', (string) $this->plan->id)
        ->set('billing_cycle', SubscriptionBillingCycle::Yearly->value)
        ->set('subscription_starts_at', now()->toDateString())
        ->set('subscription_ends_at', now()->addYear()->toDateString())
        ->call('createUser')
        ->assertHasNoErrors();

    $user = User::where('email', 'owner@example.com')->firstOrFail();

    expect($user->name)->toBe('New Owner')
        ->and($user->companies()->count())->toBe(0)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->site_admin)->toBeFalse()
        ->and($user->subscription_plan_id)->toBe($this->plan->id)
        ->and($user->subscription_ends_at?->toDateString())->toBe(now()->addYear()->toDateString())
        ->and($user->subscription_invoice_id)->not->toBeNull();

    $invoice = Invoice::query()->findOrFail($user->subscription_invoice_id);

    expect($invoice->company_id)->toBe($this->company->id)
        ->and($invoice->status)->toBe(InvoiceStatus::Posted)
        ->and($invoice->total_cents)->toBe((int) round(((float) $this->plan->yearly_price) * 100));
});

it('sends a provisioned user to company setup on login', function () {
    Livewire::test('pages::users.index', ['company' => $this->company])
        ->set('name', 'Setup User')
        ->set('email', 'setup@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->set('subscription_plan_id', (string) $this->plan->id)
        ->set('billing_cycle', SubscriptionBillingCycle::Yearly->value)
        ->set('subscription_starts_at', now()->toDateString())
        ->set('subscription_ends_at', now()->addYear()->toDateString())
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

it('refuses provisioning and subscription billing for non-site-admins', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);

    expect(fn () => app(\App\Actions\Users\ProvisionUser::class)->handle([
        'name' => 'Blocked',
        'email' => 'blocked@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'subscription_plan_id' => $this->plan->id,
        'subscription_starts_at' => now()->toDateString(),
        'subscription_ends_at' => now()->addYear()->toDateString(),
        'billing_cycle' => SubscriptionBillingCycle::Yearly->value,
    ], $this->company))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);

    expect(fn () => app(\App\Actions\Users\BillProvisionedSubscription::class)->handle(
        user: $owner,
        plan: $this->plan,
        cycle: SubscriptionBillingCycle::Yearly,
        company: $this->company,
    ))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});
