<?php

use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Locales;
use App\Support\Marketing\AboutPageContent;
use App\Support\Seo\SeoAuditor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    $this->withCookie(Locales::COOKIE, 'ar');
});

afterEach(function () {
    SiteSetting::query()->where('key', AboutPageContent::SETTING_KEY)->delete();
    Cache::forget('site_settings');
    Cache::forget(SeoAuditor::CACHE_KEY);
});

it('shows the default about page content', function () {
    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee('من نحن', false)
        ->assertSee('فيصل الحربي', false)
        ->assertSee('نبني نظاماً محاسبياً يخلي أرقام منشأتك أوضح.', false);
});

it('lets a site admin open site management and save about content', function () {
    $admin = User::factory()->siteAdmin()->create();

    $this->actingAs($admin)
        ->get(route('site-management.edit'))
        ->assertOk()
        ->assertSee(__('Site management'), false)
        ->assertSee(__('About page'), false)
        ->assertSee(__('Team members'), false)
        ->assertSee('data-test="settings-site-management"', false);

    $this->actingAs($admin);

    Livewire::test('pages::settings.site-management')
        ->set('copy.h1.ar', 'عنوان جديد لصفحة من نحن.')
        ->set('team.0.name.ar', 'سارة الاختبار')
        ->set('contactEmail', 'team@mezan.sa')
        ->call('save')
        ->assertHasNoErrors();

    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee('عنوان جديد لصفحة من نحن.', false)
        ->assertSee('سارة الاختبار', false)
        ->assertSee('team@mezan.sa', false)
        ->assertDontSee('فيصل الحربي', false);
});

it('lets a site admin add a team member with a photo', function () {
    $admin = User::factory()->siteAdmin()->create();
    $this->actingAs($admin);

    $component = Livewire::test('pages::settings.site-management')
        ->call('addMember');

    $team = $component->get('team');
    $newId = $team[array_key_last($team)]['id'];

    $component
        ->set('team.'.array_key_last($team).'.name.ar', 'عضو جديد')
        ->set('team.'.array_key_last($team).'.role.ar', 'مستشار')
        ->set('photos.'.$newId, UploadedFile::fake()->image('member.jpg', 400, 400))
        ->call('save')
        ->assertHasNoErrors();

    $saved = AboutPageContent::team('ar');
    $added = collect($saved)->firstWhere('name', 'عضو جديد');

    expect($added)->not->toBeNull()
        ->and($added['photo'])->toStartWith('marketing/team/upload-')
        ->and(is_file(public_path($added['photo'])))->toBeTrue();

    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee('عضو جديد', false)
        ->assertSee($added['photo'], false);

    if (isset($added['photo']) && is_file(public_path($added['photo']))) {
        unlink(public_path($added['photo']));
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
