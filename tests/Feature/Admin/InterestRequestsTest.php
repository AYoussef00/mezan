<?php

use App\Enums\InterestRequestStatus;
use App\Models\InterestRequest;
use App\Models\User;
use App\Support\InterestRequestOptions;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Features;
use Livewire\Livewire;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

function validInterestPayload(): array
{
    return [
        'name' => 'عبدالله السبيعي',
        'company' => 'مؤسسة الأفق',
        'phone' => '0512345678',
        'email' => 'abdullah@example.com',
        'activity' => InterestRequestOptions::ACTIVITIES[0],
        'team_size' => InterestRequestOptions::TEAM_SIZES[0],
        'needs' => [InterestRequestOptions::NEEDS[0], InterestRequestOptions::NEEDS[1]],
    ];
}

it('stores a marketing interest request from the public form', function () {
    $this->postJson(route('interest-requests.store'), validInterestPayload())
        ->assertCreated()
        ->assertJsonPath('message', __('marketing.form.success_api'));

    $this->assertDatabaseHas('interest_requests', [
        'email' => 'abdullah@example.com',
        'company_name' => 'مؤسسة الأفق',
        'status' => InterestRequestStatus::New->value,
    ]);
});

it('creates the interest_requests table if it is missing then stores the lead', function () {
    Schema::dropIfExists('interest_requests');
    expect(Schema::hasTable('interest_requests'))->toBeFalse();

    $this->postJson(route('interest-requests.store'), validInterestPayload())
        ->assertCreated()
        ->assertJsonPath('message', __('marketing.form.success_api'));

    $this->assertDatabaseHas('interest_requests', [
        'email' => 'abdullah@example.com',
        'company_name' => 'مؤسسة الأفق',
    ]);
});

it('rejects invalid marketing interest requests', function () {
    $this->postJson(route('interest-requests.store'), [
        'name' => 'ab',
        'company' => '',
        'phone' => '123',
        'email' => 'not-an-email',
        'activity' => 'invalid',
        'team_size' => 'invalid',
        'needs' => [],
    ])->assertUnprocessable();

    expect(InterestRequest::query()->count())->toBe(0);
});

it('lists interest requests for a site admin and shows a new-count badge', function () {
    $admin = User::factory()->siteAdmin()->withTwoFactor()->create();
    InterestRequest::factory()->count(2)->create();
    InterestRequest::factory()->reviewed()->create();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.requests'))
        ->assertOk()
        ->assertSee('data-test="admin-nav-requests"', false)
        ->assertSee('>2</', false);

    Livewire::actingAs($admin)
        ->test('pages::admin.requests')
        ->assertSee(InterestRequest::query()->first()->name)
        ->assertOk();
});

it('lets a site admin mark a request reviewed and closed', function () {
    $admin = User::factory()->siteAdmin()->withTwoFactor()->create();
    $request = InterestRequest::factory()->create();

    Livewire::actingAs($admin)
        ->test('pages::admin.requests')
        ->call('markReviewed', $request->id)
        ->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(InterestRequestStatus::Reviewed)
        ->and(InterestRequest::newCount())->toBe(0);

    Livewire::actingAs($admin)
        ->test('pages::admin.requests')
        ->call('markClosed', $request->id)
        ->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(InterestRequestStatus::Closed);
});

it('hides interest requests from non-admins', function () {
    $user = User::factory()->withTwoFactor()->create();
    InterestRequest::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.requests'))
        ->assertNotFound();

    Livewire::actingAs($user)
        ->test('pages::admin.requests')
        ->assertStatus(404);
});
