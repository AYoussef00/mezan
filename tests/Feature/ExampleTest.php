<?php

use App\Support\Locales;

test('guests see the marketing home page', function () {
    $this->get(route('home'))
        ->assertRedirect(route('home', ['lang' => 'ar']));

    $this->withCookie(Locales::COOKIE, 'ar')
        ->get(route('home'))
        ->assertOk()
        ->assertSee('mizan-wordmark', false)
        ->assertSee('/logo/mezan-wordmark-v3.png', false)
        ->assertSee(route('login'), false)
        ->assertSee('تعرف على وضع منشأتك', false)
        ->assertSee('برنامج محاسبة سحابي للشركات في السعودية', false)
        ->assertSee('ميزان', false)
        ->assertSee('id="register"', false)
        ->assertSee('data-mizan-contact', false)
        ->assertSee('اطلب تفعيل الحساب', false)
        ->assertSee('rel="canonical"', false)
        ->assertDontSee(route('register'), false);
});
