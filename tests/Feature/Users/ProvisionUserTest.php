<?php

use App\Actions\Users\BillProvisionedSubscription;
use App\Actions\Users\DeletePlatformUser;
use App\Actions\Users\ProvisionUser;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Enums\Section;
use App\Enums\SubscriptionBillingCycle;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\CompanyRestore;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Auth\Impersonation;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

it('lets a site admin turn the chat assistant off for a user', function () {
    $member = User::factory()->create(['name' => 'Chat Member']);
    $this->company->members()->attach($member, ['role' => CompanyRole::Owner->value]);

    expect($member->assistant_enabled)->toBeTrue();

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->call('toggleAssistant', $member->id)
        ->assertHasNoErrors();

    $member = $member->fresh();
    expect($member->assistant_enabled)->toBeFalse();

    $this->actingAs($member)
        ->get(route('dashboard', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertDontSee('data-test="platform-assistant"', false);

    // The chat is for site admins only: a non-admin never sees it, even switched on.
    $member->forceFill(['assistant_enabled' => true])->save();

    $this->actingAs($member)
        ->get(route('dashboard', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertDontSee('data-test="platform-assistant"', false);

    $member->forceFill(['site_admin' => true])->save();

    $this->actingAs($member)
        ->get(route('dashboard', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('data-test="platform-assistant"', false);
});

it('blocks non-site-admins from the users page', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($member)
        ->get(route('users.index', ['company' => $this->company->slug]))
        ->assertNotFound();
});

it('lists every user with organization and role details', function () {
    $member = User::factory()->create(['name' => 'Demo Member', 'email' => 'demo-member@example.com']);
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    $outsider = User::factory()->create(['name' => 'Other Org Owner', 'email' => 'other-owner@example.com']);
    $outsiderCompany = $outsider->currentCompany;

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee('Demo Member')
        ->assertSee('demo-member@example.com')
        ->assertSee($this->company->name)
        ->assertSee(__('Accountant'))
        ->assertSee('Other Org Owner')
        ->assertSee($outsiderCompany->name)
        ->assertSee(__('Owner'))
        ->assertSee(__('Organizations & roles'));
});

it('shows paying, trial, and neither customer types in the users table', function () {
    $trialPlan = SubscriptionPlan::factory()->create([
        'name' => 'Trial',
        'slug' => 'trial',
        'is_active' => true,
    ]);

    $paying = User::factory()->create(['name' => 'Paying Client']);
    $paying->forceFill([
        'subscription_plan_id' => $this->plan->id,
        'subscription_starts_at' => now()->toDateString(),
        'subscription_ends_at' => now()->addYear()->toDateString(),
    ])->save();
    $this->company->members()->attach($paying, ['role' => CompanyRole::Accountant->value]);

    $trial = User::factory()->create(['name' => 'Trial Client']);
    $trial->forceFill([
        'subscription_plan_id' => $trialPlan->id,
        'subscription_starts_at' => now()->toDateString(),
        'subscription_ends_at' => now()->addDays(14)->toDateString(),
    ])->save();
    $this->company->members()->attach($trial, ['role' => CompanyRole::Accountant->value]);

    $neither = User::factory()->create(['name' => 'Neither Client']);
    $this->company->members()->attach($neither, ['role' => CompanyRole::Accountant->value]);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee(__('Customer type'))
        ->assertSee(__('Paying subscriber'))
        ->assertSee(__('Trial customer'))
        ->assertSee(__('Neither'))
        ->assertSee('data-test="customer-type-paying"', false)
        ->assertSee('data-test="customer-type-trial"', false)
        ->assertSee('data-test="customer-type-neither"', false);
});

it('lists users from every organization', function () {
    $insider = User::factory()->create(['name' => 'Inside Member']);
    $this->company->members()->attach($insider, ['role' => CompanyRole::Accountant->value]);

    $outsider = User::factory()->create(['name' => 'Outside Member']);
    $outsider->currentCompany->update(['name' => 'Northwind Books']);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee('Inside Member')
        ->assertSee('Outside Member')
        ->assertSee('Northwind Books')
        ->set('search', 'Northwind')
        ->assertSee('Outside Member')
        ->assertDontSee('Inside Member');
});

it('shows a deleted organization name and role for its former members', function () {
    $outsider = User::factory()->create(['name' => 'Archived Org Owner']);
    $company = $outsider->currentCompany;
    $company->update(['name' => 'Closed Books LLC']);
    $company->delete();

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee('Archived Org Owner')
        ->assertSee('Closed Books LLC')
        ->assertSee(__('Owner'))
        ->assertSee(__('Deleted'))
        ->assertSee('data-test="membership-deleted-badge"', false);
});

it('lets a site admin sign in as a company member and return', function () {
    $member = User::factory()->create(['name' => 'Impersonated Member', 'email' => 'impersonated@example.com']);
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee(__('Actions'))
        ->assertSee('data-test="login-as-user"', false)
        ->call('loginAs', $member->id)
        ->assertRedirect(route('dashboard', ['company' => $this->company->slug]));

    expect(auth()->id())->toBe($member->id)
        ->and(Impersonation::isActive())->toBeTrue()
        ->and(Impersonation::actorId())->toBe($this->admin->id);

    $this->post(route('impersonation.stop'))
        ->assertRedirect(route('users.index', ['company' => $this->company->slug]));

    expect(auth()->id())->toBe($this->admin->id)
        ->and(Impersonation::isActive())->toBeFalse();
});

it('lets a site admin sign in as a user from another organization', function () {
    $outsider = User::factory()->create(['name' => 'Other Tenant User']);
    $outsiderCompany = $outsider->currentCompany;

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->call('loginAs', $outsider->id)
        ->assertRedirect(route('dashboard', ['company' => $outsiderCompany->slug]));

    expect(auth()->id())->toBe($outsider->id)
        ->and(Impersonation::isActive())->toBeTrue()
        ->and(Impersonation::actorId())->toBe($this->admin->id);

    $this->post(route('impersonation.stop'))
        ->assertRedirect(route('users.index', ['company' => $this->company->slug]));

    expect(auth()->id())->toBe($this->admin->id)
        ->and(Impersonation::isActive())->toBeFalse();
});

it('lets a site admin set a user password from the company users page', function () {
    $member = User::factory()->create([
        'name' => 'Password Target',
        'email' => 'password-target@example.com',
    ]);
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee('data-test="set-user-password"', false)
        ->call('openSetPassword', $member->id)
        ->set('new_password', 'new-password-123')
        ->set('new_password_confirmation', 'new-password-123')
        ->call('savePassword')
        ->assertHasNoErrors();

    auth()->logout();

    $this->post(route('login.store'), [
        'email' => 'password-target@example.com',
        'password' => 'new-password-123',
    ])->assertRedirect();

    expect(auth()->id())->toBe($member->id);
});

it('refuses password changes from non-site-admins', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    $this->actingAs($owner);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertNotFound();
});

it('lets a site admin limit sidebar sections from the company users page', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Owner->value]);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->call('openSidebarAccess', $member->id)
        ->set('sidebarCompanyId', (string) $this->company->id)
        ->set('sidebarRestrict', true)
        ->set('sidebarSections', [Section::Customers->value, Section::Hr->value])
        ->call('saveSidebarAccess')
        ->assertHasNoErrors();

    $membership = Membership::query()
        ->where('company_id', $this->company->id)
        ->where('user_id', $member->id)
        ->firstOrFail();

    expect($membership->allowed_sections)->toBe([Section::Customers->value, Section::Hr->value])
        ->and($member->canAccessSection($this->company, Section::Banking))->toBeFalse();
});

it('shows how long each user has been away and whether they are online', function () {
    $never = User::factory()->create(['name' => 'Never Opened']);
    $away = User::factory()->create(['name' => 'Away Three Days']);
    $away->loginDevices()->create([
        'device_hash' => hash('sha256', 'away-device'),
        'user_agent' => 'Test Browser',
        'ip_address' => '127.0.0.1',
        'first_seen_at' => now()->subDays(3),
        'last_seen_at' => now()->subDays(3),
    ]);

    $online = User::factory()->create(['name' => 'Online Now']);
    DB::table('sessions')->insert([
        'id' => 'online-now-session',
        'user_id' => $online->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Test Browser',
        'payload' => '',
        'last_activity' => time(),
    ]);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee(__('Presence'))
        ->assertSee(__('Days not opened'))
        ->assertSee('Never Opened')
        ->assertSee(__('Never signed in'))
        ->assertSee('Away Three Days')
        ->assertSee(__(':count days', ['count' => 3]))
        ->assertSee('Online Now')
        ->assertSee(__('Today'))
        ->assertSee(__('Online'))
        ->assertSee(__('Offline'))
        ->assertSee('data-test="presence-online"', false)
        ->assertSee('data-test="presence-offline"', false)
        ->assertSee('data-test="user-days-not-opened"', false);
});

it('lets a site admin delete a user from the company users page', function () {
    $member = User::factory()->create([
        'name' => 'Delete Target',
        'email' => 'delete-target@example.com',
    ]);
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    $bank = Account::query()
        ->withoutGlobalScopes()
        ->where('company_id', $member->current_company_id)
        ->where('subtype', AccountSubtype::Bank->value)
        ->orderBy('code')
        ->first();

    if ($bank !== null) {
        BankReconciliation::factory()->completed()->create([
            'company_id' => $bank->company_id,
            'account_id' => $bank->id,
            'completed_by_user_id' => $member->id,
        ]);
    }

    CompanyRestore::factory()->create([
        'requested_by_user_id' => $member->id,
    ]);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertSee('data-test="delete-user"', false)
        ->call('deleteUser', $member->id)
        ->assertHasNoErrors()
        ->assertDontSee('Delete Target');

    expect(User::query()->whereKey($member->id)->exists())->toBeFalse()
        ->and(CompanyRestore::query()->where('requested_by_user_id', $this->admin->id)->exists())->toBeTrue();
});

it('refuses to delete the signed-in site admin or the last usable site admin', function () {
    Livewire::test('pages::users.index', ['company' => $this->company])
        ->call('deleteUser', $this->admin->id)
        ->assertHasNoErrors();

    expect($this->admin->fresh())->not->toBeNull();

    $otherAdmin = User::factory()->siteAdmin()->create(['name' => 'Other Admin']);
    app(DeletePlatformUser::class)->handle($this->admin, $otherAdmin);

    expect(User::query()->whereKey($otherAdmin->id)->exists())->toBeFalse();

    $disabledActor = User::factory()->siteAdmin()->create();
    $disabledActor->forceFill(['disabled_at' => now()])->save();
    $lastAdmin = User::factory()->siteAdmin()->create();

    User::query()
        ->where('site_admin', true)
        ->whereKeyNot($lastAdmin->id)
        ->update(['disabled_at' => now()]);

    expect(fn () => app(DeletePlatformUser::class)->handle($disabledActor, $lastAdmin->fresh()))
        ->toThrow(HttpException::class);

    expect($lastAdmin->fresh())->not->toBeNull();
});

it('refuses user deletion from non-site-admins', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $member = User::factory()->create(['name' => 'Keep Me']);
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);

    $this->actingAs($owner);

    Livewire::test('pages::users.index', ['company' => $this->company])
        ->assertNotFound();

    expect(User::query()->whereKey($member->id)->exists())->toBeTrue();
});

it('refuses provisioning and subscription billing for non-site-admins', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);

    expect(fn () => app(ProvisionUser::class)->handle([
        'name' => 'Blocked',
        'email' => 'blocked@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'subscription_plan_id' => $this->plan->id,
        'subscription_starts_at' => now()->toDateString(),
        'subscription_ends_at' => now()->addYear()->toDateString(),
        'billing_cycle' => SubscriptionBillingCycle::Yearly->value,
    ], $this->company))->toThrow(HttpException::class);

    expect(fn () => app(BillProvisionedSubscription::class)->handle(
        user: $owner,
        plan: $this->plan,
        cycle: SubscriptionBillingCycle::Yearly,
        company: $this->company,
    ))->toThrow(HttpException::class);
});
