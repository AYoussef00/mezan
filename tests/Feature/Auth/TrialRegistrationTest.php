<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use App\Notifications\Users\TrialUserRegistered;
use App\Support\Locales;
use App\Support\SiteSettings;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    SiteSettings::set('registrations_enabled', true);
});

test('self-serve registration creates a 14-day trial with phone and locale', function () {
    Notification::fake();

    User::factory()->siteAdmin()->create(['email' => 'admin@example.com']);

    $this->withCookie(Locales::COOKIE, 'ar')
        ->post(route('register.store'), [
            'name' => 'Trial User',
            'email' => 'trial@example.com',
            'phone' => '0501234567',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => '1',
        ])
        ->assertSessionHasNoErrors();

    $user = User::where('email', 'trial@example.com')->firstOrFail();

    expect($user->phone)->toBe('0501234567')
        ->and($user->locale)->toBe('ar')
        ->and($user->site_admin)->toBeFalse()
        ->and($user->subscriptionPlan?->slug)->toBe('trial')
        ->and($user->subscription_starts_at?->toDateString())->toBe(now()->toDateString())
        ->and($user->subscription_ends_at?->toDateString())->toBe(now()->addDays(CreateNewUser::TRIAL_DAYS)->toDateString())
        ->and($user->companies()->count())->toBe(0);

    Notification::assertSentTo(
        User::where('email', 'admin@example.com')->first(),
        TrialUserRegistered::class,
    );
});

test('self-serve registration skips email verification by default', function () {
    Notification::fake();

    User::factory()->siteAdmin()->create();

    $this->post(route('register.store'), [
        'name' => 'Direct User',
        'email' => 'direct@example.com',
        'phone' => '0501234567',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    $user = User::where('email', 'direct@example.com')->firstOrFail();

    expect($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertNotSentTo($user, VerifyEmail::class);
});

test('self-serve registration requires email verification when the admin turns it on', function () {
    Notification::fake();
    SiteSettings::set('email_verification_required', true);

    User::factory()->siteAdmin()->create();

    $this->post(route('register.store'), [
        'name' => 'Verify User',
        'email' => 'verify@example.com',
        'phone' => '0501234567',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    expect(User::where('email', 'verify@example.com')->firstOrFail()->hasVerifiedEmail())->toBeFalse();
});

test('with the trial off, new signups are held until an admin activates them', function () {
    Notification::fake();
    SiteSettings::set('trial_enabled', false);

    User::factory()->siteAdmin()->create();

    $this->post(route('register.store'), [
        'name' => 'Held User',
        'email' => 'held@example.com',
        'phone' => '0501234567',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    $user = User::where('email', 'held@example.com')->firstOrFail();

    expect($user->subscription_plan_id)->toBeNull()
        ->and($user->subscriptionRequiresRenewal())->toBeTrue();

    $this->actingAs($user)
        ->get(route('subscription.expired'))
        ->assertOk()
        ->assertSee(__('Your account is awaiting activation'), false);
});

test('login adopts the marketing locale onto the user profile', function () {
    $user = User::factory()->create([
        'email' => 'locale-user@example.com',
        'password' => 'password',
        'locale' => null,
    ]);

    $this->withCookie(Locales::COOKIE, 'ar')
        ->post(route('login.store'), [
            'email' => 'locale-user@example.com',
            'password' => 'password',
        ])
        ->assertRedirect();

    expect($user->fresh()->locale)->toBe('ar');
});

test('expired trial users are redirected to the subscription expired page', function () {
    $user = User::factory()->create([
        'subscription_ends_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard', ['company' => $user->currentCompany->slug]))
        ->assertRedirect(route('subscription.expired'));
});
