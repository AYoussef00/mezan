<?php

use App\Models\SubscriptionPlan;
use App\Models\User;

it('redirects an expired subscriber to the renew page after login', function () {
    $plan = SubscriptionPlan::factory()->create();

    $user = User::factory()->create();
    $user->forceFill([
        'subscription_plan_id' => $plan->id,
        'subscription_starts_at' => now()->subYear()->toDateString(),
        'subscription_ends_at' => now()->subDay()->toDateString(),
    ])->save();

    $this->actingAs($user)
        ->get(route('dashboard', ['company' => $user->currentCompany->slug]))
        ->assertRedirect(route('subscription.expired'));
});

it('lets an active subscriber reach the dashboard', function () {
    $plan = SubscriptionPlan::factory()->create();

    $user = User::factory()->create();
    $user->forceFill([
        'subscription_plan_id' => $plan->id,
        'subscription_starts_at' => now()->subMonth()->toDateString(),
        'subscription_ends_at' => now()->addMonth()->toDateString(),
    ])->save();

    $this->actingAs($user)
        ->get(route('dashboard', ['company' => $user->currentCompany->slug]))
        ->assertOk();
});

it('never gates a site admin on subscription dates', function () {
    $plan = SubscriptionPlan::factory()->create();

    $admin = User::factory()->siteAdmin()->create();
    $admin->forceFill([
        'subscription_plan_id' => $plan->id,
        'subscription_starts_at' => now()->subYear()->toDateString(),
        'subscription_ends_at' => now()->subDay()->toDateString(),
    ])->save();

    $this->actingAs($admin)
        ->get(route('dashboard', ['company' => $admin->currentCompany->slug]))
        ->assertOk();
});

it('shows the renew page to an expired user', function () {
    $plan = SubscriptionPlan::factory()->create(['name' => 'Growth']);

    $user = User::factory()->create();
    $user->forceFill([
        'subscription_plan_id' => $plan->id,
        'subscription_starts_at' => now()->subYear()->toDateString(),
        'subscription_ends_at' => now()->subDays(3)->toDateString(),
    ])->save();

    $this->actingAs($user)
        ->get(route('subscription.expired'))
        ->assertOk()
        ->assertSee(__('Your trial or subscription has ended'), false)
        ->assertSee('Growth', false);
});
