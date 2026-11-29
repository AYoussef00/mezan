<?php

use App\Models\SubscriptionPlan;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->siteAdmin()->create();
    $this->actingAs($this->admin);
});

it('lets a site admin create a subscription plan with pricing and features', function () {
    Livewire::test('pages::admin.plans')
        ->call('openCreate')
        ->set('name', 'Professional')
        ->set('description', 'For growing teams')
        ->set('monthly_price', '299')
        ->set('yearly_price', '2990')
        ->set('currency', 'SAR')
        ->set('features', ['Invoices', 'Reports', 'Priority support'])
        ->call('savePlan')
        ->assertHasNoErrors();

    $plan = SubscriptionPlan::query()->where('slug', 'professional')->firstOrFail();

    expect($plan->name)->toBe('Professional')
        ->and((float) $plan->monthly_price)->toBe(299.0)
        ->and((float) $plan->yearly_price)->toBe(2990.0)
        ->and($plan->featureList())->toBe(['Invoices', 'Reports', 'Priority support'])
        ->and($plan->is_active)->toBeTrue();
});

it('blocks non-site-admins from the plans page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::admin.plans')->assertStatus(404);
});
