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

it('reads the organization tax number even when the model is offline', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);
    $user = User::factory()->create(['locale' => 'ar']);
    $this->actingAs($user);
    $user->currentCompany->update(['tax_number' => '311456789100003']);

    Livewire::test('platform-assistant')
        ->set('draft', 'الرقم الضريبي كام؟')
        ->call('send')
        ->call('reply')
        ->assertSee('311456789100003');
});

it('answers from the local guide when no AI key is configured', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);

    $user = User::factory()->create(['locale' => 'ar']);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'فين الفواتير؟')
        ->call('send')
        ->call('reply')
        ->assertSee('المبيعات');
});

it('explains a quote and the financial statements as numbered steps', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);

    $user = User::factory()->create(['locale' => 'ar']);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'ازاي اعمل عرض سعر؟')
        ->call('send')
        ->call('reply')
        ->assertSee('<ol>', false)
        ->assertSee('<li>افتح «مبيعات»', false)
        ->assertSee('عروض الأسعار');

    Livewire::test('platform-assistant')
        ->set('draft', 'فين القوائم المالية؟')
        ->call('send')
        ->call('reply')
        ->assertSee('التقارير')
        ->assertSee('قائمة الدخل')
        ->assertSee('الميزانية العمومية');
});

it('greets casual Arabic without listing invoices', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);

    $user = User::factory()->create(['locale' => 'ar']);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'هلا حياك')
        ->call('send')
        ->call('reply')
        ->assertSee('هلا فيك')
        ->assertDontSee('شايف أحدث');
});

it('answers a greeting like a person when no AI key is configured', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);

    $user = User::factory()->create(['locale' => 'en', 'name' => 'Sara']);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'how are you?')
        ->call('send')
        ->call('reply')
        ->assertSee("I'm good", false)
        ->assertDontSee('I can help you move around');
});

it('answers how many users belong to the company', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);

    $user = User::factory()->create(['locale' => 'ar']);
    $company = Company::factory()->create(['name' => 'Basmah']);
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $company);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'عاوز اعرف كام مستخدم عندي')
        ->call('send')
        ->assertSee('عاوز اعرف كام مستخدم عندي')
        ->assertDontSee('عدد المستخدمين')
        ->call('reply')
        ->assertSee('عدد المستخدمين في Basmah هو 1');
});

it('clears the conversation back to the greeting', function () {
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);

    $user = User::factory()->create(['locale' => 'en']);
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('open', true)
        ->assertSee('data-test="platform-assistant-clear"', false)
        ->set('draft', 'hello there')
        ->call('send')
        ->call('reply')
        ->assertSee('hello there')
        ->call('clear')
        ->assertDontSee('hello there')
        ->assertSee('I am here in this workspace');
});

it('uses OpenAI when an API key is configured', function () {
    config([
        'services.openai.key' => 'test-key',
        'services.openai.base_url' => 'https://api.openai.com/v1',
        'assistant.min_reply_ms' => 0,
    ]);

    Http::fake([
        'api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'افتح شاشة التقارير.']]],
        ]),
    ]);

    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('platform-assistant')
        ->set('draft', 'وين التقارير؟')
        ->call('send')
        ->call('reply')
        ->assertSee('افتح شاشة التقارير');
});
