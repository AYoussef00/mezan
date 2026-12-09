<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('seeds the requested local admin', function () {
    (new AdminUserSeeder)->run();

    $admin = User::query()->where('email', 'admin@gmail.com')->first();

    expect($admin)->not->toBeNull()
        ->and($admin->site_admin)->toBeTrue()
        ->and(Hash::check('password123098', $admin->password))->toBeTrue();
});

it('shows the assistant only after sign-in', function () {
    $user = User::factory()->create();
    $company = Company::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $this->get(route('login'))->assertDontSee('data-test="platform-assistant"', false);

    $this->actingAs($user)
        ->get(route('dashboard', ['company' => $company->slug]))
        ->assertOk()
        ->assertSee('data-test="platform-assistant"', false);
});

it('sits on the right in English and the left in Arabic, with the mezan mark', function () {
    $user = User::factory()->create(['locale' => 'en']);
    $this->actingAs($user);
    app()->setLocale('en');

    Livewire::test('platform-assistant')
        ->assertSee('data-side="right"', false)
        ->assertSee(config('brand.logo_mark'), false);

    app()->setLocale('ar');

    Livewire::test('platform-assistant')
        ->assertSee('data-side="left"', false);
});

it('answers from the local guide when no AI key is configured', function () {
    config(['services.anthropic.key' => null]);

    $user = User::factory()->create(['locale' => 'ar']);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'فين الفواتير؟')
        ->call('send')
        ->assertSee('المبيعات');
});

it('uses Claude when an API key is configured', function () {
    config(['services.anthropic.key' => 'test-key', 'services.anthropic.base_url' => 'https://api.anthropic.com']);

    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'افتح شاشة التقارير.']],
        ]),
    ]);

    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'وين التقارير؟')
        ->call('send')
        ->assertSee('افتح شاشة التقارير');
});
