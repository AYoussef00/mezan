<?php

use App\Support\Locales;

test('guests see the marketing home page', function () {
    $this->get(route('home'))
        ->assertRedirect(route('home', ['lang' => 'ar']));

    $this->withCookie(Locales::COOKIE, 'ar')
        ->get(route('home'))
        ->assertOk()
        ->assertSee('MIZAN', false)
        ->assertSee(route('login'), false)
        ->assertSee('خلّ إدارة أعمالك', false)
        ->assertSee('ميزان', false)
        ->assertSee('id="register"', false)
        ->assertSee('data-mizan-contact', false)
        ->assertSee('أرسل طلب التسجيل', false)
        ->assertDontSee(route('register'), false);
});
