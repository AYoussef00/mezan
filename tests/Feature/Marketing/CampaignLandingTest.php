<?php

use App\Enums\InterestRequestStatus;
use App\Models\InterestRequest;
use App\Models\User;
use App\Notifications\Marketing\CampaignLeadReceived;
use App\Support\Locales;
use App\Support\Marketing\CampaignContent;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->withCookie(Locales::COOKIE, 'ar');
    app()->setLocale('ar');
});

function campaignLead(array $overrides = []): array
{
    return array_replace([
        'business_status' => 'cr',
        'first_name' => 'محمد',
        'last_name' => 'العتيبي',
        'phone_country' => 'SA',
        'phone' => '050 123 4567',
        'email' => 'Owner@Alnada.sa',
        'company' => 'كافيه الندى',
        'activity' => 'cafe',
        'size' => '2_3',
        'consent' => '1',
        'website' => '',
        'elapsed_ms' => 9000,
        'attribution' => [
            'utm_source' => 'google',
            'utm_medium' => 'ppc',
            'utm_campaign' => 'PMax_POS_AR',
            'gclid' => 'Cj0KCQiA3KjZBhDW',
            'landing' => '/campaigns/pos?gclid=Cj0KCQiA3KjZBhDW',
            'evil' => 'dropped',
        ],
    ], $overrides);
}

it('serves the point of sale campaign page without search indexing', function () {
    $this->get(route('campaigns.show', 'pos'))
        ->assertOk()
        ->assertSee(__('campaigns.pos.title_highlight'))
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertSee('action="'.route('campaigns.leads.store', 'pos').'"', false)
        ->assertSee('data-campaign-demo', false)
        ->assertSee(__('campaigns.pos.faq.0.q'))
        ->assertSee('<svg', false)
        ->assertDontSee('id="social-title"', false)
        ->assertDontSee(__('campaigns.rating.score', ['score' => '4.8']));

    $this->get(route('campaigns.show', ['campaign' => 'pos', 'lang' => 'en']))
        ->assertOk()
        ->assertSee('dir="ltr"', false)
        ->assertSee(__('campaigns.pos.title_highlight', [], 'en'));
});

it('returns 404 for an unknown campaign', function () {
    $this->get('/campaigns/unknown')->assertNotFound();
});

it('keeps campaign pages out of the sitemap', function () {
    $this->get(route('sitemap'))->assertOk()->assertDontSee('/campaigns/', false);
});

it('stores a campaign lead with its ad attribution and tells the sales team', function () {
    Notification::fake();
    config(['marketing.leads_notify' => 'sales@mezan.sa, not-an-email']);
    $admin = User::factory()->siteAdmin()->create();

    $this->postJson(route('campaigns.leads.store', 'pos'), campaignLead())->assertCreated();

    $lead = InterestRequest::query()->sole();
    expect($lead->source)->toBe('pos')
        ->and($lead->name)->toBe('محمد العتيبي')
        ->and($lead->phone)->toBe('+966501234567')
        ->and($lead->email)->toBe('owner@alnada.sa')
        ->and($lead->activity)->toBe('cafe')
        ->and($lead->team_size)->toBeNull()
        ->and($lead->status)->toBe(InterestRequestStatus::New)
        ->and($lead->details)->toMatchArray(['business_status' => 'cr', 'size' => '2_3', 'locale' => 'ar'])
        ->and($lead->attribution)->toMatchArray(['utm_campaign' => 'PMax_POS_AR', 'gclid' => 'Cj0KCQiA3KjZBhDW'])
        ->and($lead->attribution)->not->toHaveKey('evil')
        ->and($lead->summary())->toContain(__('campaigns.pos.options.activities.cafe'));

    Notification::assertSentTo($admin, CampaignLeadReceived::class);
    Notification::assertSentOnDemand(CampaignLeadReceived::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'sales@mezan.sa');
    Notification::assertSentOnDemandTimes(CampaignLeadReceived::class, 1);

    $mail = (new CampaignLeadReceived($lead))->toMail($admin);
    expect($mail->subject)->toContain('كافيه الندى')
        ->and(implode("\n", $mail->introLines))->toContain('+966501234567')->toContain('google / PMax_POS_AR');
});

it('validates the lead form per country', function () {
    $this->postJson(route('campaigns.leads.store', 'pos'), campaignLead([
        'phone' => '0412345678',
        'consent' => '',
        'activity' => 'bank',
        'business_status' => '',
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['phone', 'consent', 'activity', 'business_status'])
        ->assertJsonPath('errors.phone.0', __('campaigns.form.errors.phone'));

    $this->postJson(route('campaigns.leads.store', 'pos'), campaignLead(['phone_country' => 'AE', 'phone' => '0501234567']))
        ->assertCreated();

    expect(InterestRequest::query()->sole()->phone)->toBe('+971501234567');
});

it('quietly drops bot submissions', function (array $overrides) {
    Notification::fake();

    $this->postJson(route('campaigns.leads.store', 'pos'), campaignLead($overrides))->assertCreated();

    expect(InterestRequest::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'honeypot filled' => [['website' => 'http://spam.example']],
    'filled too fast' => [['elapsed_ms' => 300]],
]);

it('shows the offer only while it runs and only in the languages it was written for', function () {
    CampaignContent::save([
        'offer' => [
            'enabled' => true,
            'ends_on' => now('Asia/Riyadh')->addDays(3)->format('Y-m-d'),
            'ar' => ['badge' => 'عرض نهاية العام', 'headline' => 'خصم 30% على الباقة السنوية', 'note' => ''],
            'en' => ['badge' => '', 'headline' => '', 'note' => ''],
        ],
    ]);

    $this->get(route('campaigns.show', 'pos'))->assertOk()->assertSee('خصم 30% على الباقة السنوية')->assertSee('عرض نهاية العام');
    $this->get(route('campaigns.show', ['campaign' => 'pos', 'lang' => 'en']))->assertOk()->assertDontSee('خصم 30%');

    $this->travelTo(now('Asia/Riyadh')->addDays(4));
    expect(CampaignContent::offer('ar'))->toBeNull();
    $this->get(route('campaigns.show', ['campaign' => 'pos', 'lang' => 'ar']))->assertOk()->assertDontSee('خصم 30% على الباقة السنوية');
});

it('shows ratings, figures and testimonials only once an admin enters them', function () {
    CampaignContent::save([
        'rating' => ['score' => '4.9', 'count' => '210', 'source' => 'Google'],
        'stats' => [['value' => '+1,200', 'ar' => 'عملية بيع يومياً', 'en' => 'sales a day']],
        'testimonials' => [
            ['name' => 'سارة', 'role' => 'مالكة كافيه', 'quote' => 'الكاشير ما وقف ولا مرة', 'locale' => 'ar'],
            ['name' => 'John', 'role' => 'Owner', 'quote' => 'Never stopped once', 'locale' => 'en'],
        ],
    ]);

    $this->get(route('campaigns.show', 'pos'))
        ->assertOk()
        ->assertSee('id="social-title"', false)
        ->assertSee('4.9 / 5')
        ->assertSee('+210')
        ->assertSee('عملية بيع يومياً')
        ->assertSee('الكاشير ما وقف ولا مرة')
        ->assertDontSee('Never stopped once');
});

it('lets a site admin manage campaign content', function () {
    $admin = User::factory()->siteAdmin()->withTwoFactor()->create();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.campaigns'))
        ->assertOk()
        ->assertSee('data-test="admin-nav-campaigns"', false)
        ->assertSee(route('campaigns.show', 'pos'));

    Livewire::actingAs($admin)
        ->test('pages::admin.campaigns')
        ->set('offerEnabled', true)
        ->call('save')
        ->assertHasErrors(['offer.ar.headline'])
        ->set('offer.ar.headline', 'خصم 30%')
        ->set('offerEndsOn', '2027-01-31')
        ->set('ratingScore', '7')
        ->call('save')
        ->assertHasErrors(['ratingScore'])
        ->set('ratingScore', '4.8')
        ->set('ratingSource', 'Google')
        ->call('addStat')
        ->set('stats.0.value', '+500')
        ->set('stats.0.ar', 'منشأة')
        ->call('addTestimonial')
        ->set('testimonials.0.name', 'فهد')
        ->set('testimonials.0.quote', 'ممتاز')
        ->call('save')
        ->assertHasNoErrors();

    $content = CampaignContent::raw();
    expect($content['offer'])->toMatchArray(['enabled' => true, 'ends_on' => '2027-01-31'])
        ->and($content['offer']['ar']['headline'])->toBe('خصم 30%')
        ->and(CampaignContent::rating())->toMatchArray(['score' => '4.8', 'source' => 'Google'])
        ->and(CampaignContent::stats('ar'))->toBe([['value' => '+500', 'label' => 'منشأة']])
        ->and(CampaignContent::testimonials('ar'))->toHaveCount(1);
});

it('hides the campaigns admin page from non-admins', function () {
    $user = User::factory()->withTwoFactor()->create();

    Livewire::actingAs($user)->test('pages::admin.campaigns')->assertStatus(404);
});

it('filters admin requests by campaign and shows the ad source', function () {
    $admin = User::factory()->siteAdmin()->withTwoFactor()->create();
    InterestRequest::factory()->create(['company_name' => 'Website Co']);
    $this->postJson(route('campaigns.leads.store', 'pos'), campaignLead())->assertCreated();

    Livewire::actingAs($admin)
        ->test('pages::admin.requests')
        ->set('sourceFilter', 'pos')
        ->assertSee('كافيه الندى')
        ->assertSee('google / ppc · PMax_POS_AR')
        ->assertSee(__('campaigns.pos.admin_name'))
        ->assertDontSee('Website Co');
});
