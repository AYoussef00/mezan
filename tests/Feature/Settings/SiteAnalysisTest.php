<?php

use App\Models\SiteVisit;
use App\Models\User;
use App\Support\Locales;
use Livewire\Livewire;

it('records a guest marketing visit with country and time', function () {
    $this->withHeaders([
        'CF-IPCountry' => 'SA',
        'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
    ])->get(route('marketing.about'))
        ->assertOk();

    $visit = SiteVisit::query()->first();

    expect($visit)->not->toBeNull()
        ->and($visit->page_slug)->toBe('about')
        ->and($visit->path)->toBe('/about')
        ->and($visit->country_code)->toBe('SA')
        ->and($visit->is_local)->toBeFalse()
        ->and($visit->visited_at)->not->toBeNull();
});

it('records a local guest homepage visit without a country header', function () {
    $this->withCookie(Locales::COOKIE, 'ar')
        ->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
        ])->get(route('home'))
        ->assertOk();

    $visit = SiteVisit::query()->first();

    expect(SiteVisit::query()->count())->toBe(1)
        ->and($visit->page_slug)->toBe('home')
        ->and($visit->path)->toBe('/')
        ->and($visit->is_local)->toBeTrue()
        ->and($visit->country_code)->toBeNull();
});

it('does not record the first homepage locale redirect', function () {
    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
    ])
        ->get('/')
        ->assertRedirect(route('home', [Locales::QUERY => 'ar']));

    expect(SiteVisit::query()->count())->toBe(0);
});

it('does not record bots or signed-in staff visits', function () {
    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
    ])->get(route('marketing.about'))
        ->assertOk();

    $this->actingAs(User::factory()->create())
        ->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
        ])
        ->get(route('marketing.about'))
        ->assertOk();

    expect(SiteVisit::query()->count())->toBe(0);
});

it('shows the site analysis page to a site admin', function () {
    $admin = User::factory()->siteAdmin()->create();

    SiteVisit::query()->create([
        'visited_at' => now(),
        'path' => '/about',
        'page_slug' => 'about',
        'locale' => 'ar',
        'country_code' => 'SA',
        'is_local' => false,
        'visitor_hash' => str_repeat('a', 64),
    ]);

    $this->actingAs($admin)
        ->get(route('site-analysis.edit'))
        ->assertOk()
        ->assertSee(__('Site analysis'), false)
        ->assertSee(__('SEO score'), false)
        ->assertSee(__('How the site appears in Google'), false)
        ->assertSee(__('Website visits'), false)
        ->assertSee('/about', false)
        ->assertSee('data-test="google-preview"', false)
        ->assertSee('data-test="settings-site-analysis"', false);
});

it('hides the site analysis page from regular users', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee('data-test="settings-site-analysis"', false);

    $this->actingAs($user)
        ->get(route('site-analysis.edit'))
        ->assertNotFound();

    Livewire::actingAs($user)
        ->test('pages::settings.site-analysis')
        ->assertNotFound();
});

it('lets a site admin refresh the seo audit', function () {
    $admin = User::factory()->siteAdmin()->create();

    $this->actingAs($admin);

    Livewire::test('pages::settings.site-analysis')
        ->assertSee(__('SEO score'))
        ->call('refreshAudit')
        ->assertHasNoErrors();
});
