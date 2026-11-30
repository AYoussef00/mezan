<?php

use App\Support\Locales;

test('guests see the marketing home page', function () {
    $this->get(route('home'))
        ->assertRedirect(route('home', ['lang' => 'ar']));

    $this->withCookie(Locales::COOKIE, 'ar')
        ->get(route('home'))
        ->assertOk()
        ->assertSee('mizan-wordmark', false)
        ->assertSee('/logo/mezan-wordmark-v4.png', false)
        ->assertSee(route('login'), false)
        ->assertSee('تعرّف على وضع منشأتك', false)
        ->assertSee('برنامج محاسبة سحابي للشركات في السعودية', false)
        ->assertSee('mezan', false)
        ->assertSee('id="register"', false)
        ->assertSee('data-mizan-contact', false)
        ->assertSee('ابدأ تجربتك المجانية', false)
        ->assertSee('rel="canonical"', false)
        ->assertSee(route('register', ['lang' => 'ar']), false);
});
