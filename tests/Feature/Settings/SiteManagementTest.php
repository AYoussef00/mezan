<?php

use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Locales;
use App\Support\Marketing\AboutPageContent;
use App\Support\Seo\SeoAuditor;
use App\Support\SiteSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    $this->withCookie(Locales::COOKIE, 'ar');
});

afterEach(function () {
    SiteSetting::query()
        ->whereIn('key', [AboutPageContent::SETTING_KEY, AboutPageContent::LEGACY_SETTING_KEY])
        ->delete();
    Cache::forget('site_settings');
    Cache::forget(SeoAuditor::CACHE_KEY);
});

it('shows the default about page with every brand section and the CEO message', function () {
    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSeeInOrder([
            'نؤمن بأن كل منشأة تستحق صورة مالية واضحة.',
            'id="who-we-are"',
            'id="our-story"',
            'id="mission-vision"',
            'id="philosophy"',
            'id="values"',
            'id="leadership"',
            'id="commitment"',
            'id="get-to-know-us"',
        ], false)
        ->assertSee('فيصل الحربي', false)
        ->assertSee('hello@mezan.sa', false)
        ->assertDontSee('mezan-team-card', false);
});

it('keeps the saved CEO and contact details from the earlier layout but not its copy', function () {
    SiteSettings::set(AboutPageContent::LEGACY_SETTING_KEY, [
        'copy' => ['h1' => ['ar' => 'عنوان قديم محفوظ.', 'en' => 'Old saved headline.']],
        'contact' => ['email' => 'legacy@mezan.sa', 'phone' => '0110000000'],
        'ceo' => ['name' => ['ar' => 'اسم محفوظ', 'en' => 'Saved Name']],
    ]);

    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee('نؤمن بأن كل منشأة تستحق صورة مالية واضحة.', false)
        ->assertDontSee('عنوان قديم محفوظ.', false)
        ->assertSee('legacy@mezan.sa', false)
        ->assertSee('اسم محفوظ', false);
});

it('lets a site admin open site management and save about content and CEO message', function () {
    $admin = User::factory()->siteAdmin()->create();

    $this->actingAs($admin)
        ->get(route('site-management.edit'))
        ->assertOk()
        ->assertSee(__('Site management'), false)
        ->assertSee(__('About page'), false)
        ->assertSee('data-test="ceo-editor"', false)
        ->assertSee('data-test="page-images-editor"', false)
        ->assertSee('data-test="settings-site-management"', false);

    $this->actingAs($admin);

    Livewire::test('pages::settings.site-management')
        ->set('copy.h1.ar', 'عنوان جديد لصفحة من نحن.')
        ->set('ceo.name.ar', 'عبدالرحمن يوسف')
        ->set('ceo.role.ar', 'المؤسس والرئيس التنفيذي')
        ->set('ceo.headline.ar', 'نرتقي بتجربة المحاسبة السحابية للمنشآت.')
        ->set('ceo.message.ar', 'رسالة جديدة من الرئيس التنفيذي حول رؤية المنصة.')
        ->set('contactEmail', 'ceo@mezan.sa')
        ->call('save')
        ->assertHasNoErrors();

    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee('عنوان جديد لصفحة من نحن.', false)
        ->assertSee('عبدالرحمن يوسف', false)
        ->assertSee('المؤسس والرئيس التنفيذي', false)
        ->assertSee('نرتقي بتجربة المحاسبة السحابية للمنشآت.', false)
        ->assertSee('رسالة جديدة من الرئيس التنفيذي حول رؤية المنصة.', false)
        ->assertSee('ceo@mezan.sa', false)
        ->assertDontSee('فيصل الحربي', false);
});

it('lets a site admin upload the CEO photo and hero image', function () {
    $admin = User::factory()->siteAdmin()->create();
    $this->actingAs($admin);

    Livewire::test('pages::settings.site-management')
        ->set('ceoPhoto', UploadedFile::fake()->image('ceo.jpg', 800, 1000))
        ->set('heroPhoto', UploadedFile::fake()->image('hero.jpg', 1200, 750))
        ->call('save')
        ->assertHasNoErrors();

    $ceo = AboutPageContent::ceo('ar');
    $media = AboutPageContent::media();

    expect($ceo['photo'])->toStartWith('marketing/about/upload-')
        ->and(is_file(public_path($ceo['photo'])))->toBeTrue()
        ->and($media['hero_photo'])->toStartWith('marketing/about/upload-')
        ->and(is_file(public_path($media['hero_photo'])))->toBeTrue();

    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee($ceo['photo'], false)
        ->assertSee($media['hero_photo'], false);

    foreach ([$ceo['photo'], $media['hero_photo']] as $path) {
        if (is_file(public_path($path))) {
            unlink(public_path($path));
        }
    }
});

it('hides site management from regular users', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee('data-test="settings-site-management"', false);

    $this->actingAs($user)
        ->get(route('site-management.edit'))
        ->assertNotFound();
});
