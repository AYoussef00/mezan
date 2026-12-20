<?php

use App\Support\Locales;

it('redirects a first marketing visit to Arabic', function () {
    $this->get(route('home'))
        ->assertRedirect(route('home', [Locales::QUERY => 'ar']));
});

it('serves the marketing home in Arabic RTL by default', function () {
    $this->withCookie(Locales::COOKIE, 'ar')
        ->get(route('home'))
        ->assertOk()
        ->assertSee('lang="ar"', false)
        ->assertSee('dir="rtl"', false)
        ->assertSee('اطلب حسابك')
        ->assertDontSee('Start free trial', false);
});

it('flips the marketing home to English LTR when ?lang=en', function () {
    $this->get(route('home', ['lang' => 'en']))
        ->assertOk()
        ->assertSee('lang="en"', false)
        ->assertSee('dir="ltr"', false)
        ->assertSee('Start free trial')
        ->assertSee('Know where your business stands')
        ->assertDontSee('اطلب حسابك', false);
});

it('keeps Arabic RTL when ?lang=ar', function () {
    $this->get(route('home', ['lang' => 'ar']))
        ->assertOk()
        ->assertSee('lang="ar"', false)
        ->assertSee('dir="rtl"', false)
        ->assertSee('اطلب حسابك');
});

it('applies locale direction on marketing landing chrome', function () {
    $this->get(route('marketing.accounting-software', ['lang' => 'en']))
        ->assertOk()
        ->assertSee('lang="en"', false)
        ->assertSee('dir="ltr"', false)
        ->assertSee('Log in')
        ->assertSee('data-test="language-switcher"', false);
});

it('serves the about page in English when requested', function () {
    $this->get(route('marketing.about', ['lang' => 'en']))
        ->assertOk()
        ->assertSee('lang="en"', false)
        ->assertSee('dir="ltr"', false)
        ->assertSee('About us')
        ->assertSee('Faisal Al-Harbi')
        ->assertSee('Chief Executive Officer')
        ->assertDontSee('فيصل الحربي', false);
});
