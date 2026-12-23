<?php

use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Models\User;
use App\Support\Assistant\OrganizationSetup;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function setupResponse(string $intent, string $reply = '', array $answers = [], ?string $field = null): array
{
    return ['choices' => [['message' => ['content' => json_encode(compact('intent', 'reply', 'answers', 'field'))]]]];
}

beforeEach(function () {
    Storage::fake('local');
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);
    Http::preventStrayRequests();
    $this->owner = User::factory()->create(['locale' => 'ar']);
    $this->owner->companies()->detach();
    $this->owner->forceFill(['current_company_id' => null])->save();
    $this->actingAs($this->owner->fresh());
    app()->setLocale('ar');
});

it('opens setup before the first company, respects the switch and keeps the standard wizard', function () {
    // The chat is for site admins only.
    $admin = $this->owner->fresh();
    $admin->forceFill(['site_admin' => true, 'assistant_enabled' => true])->save();

    $this->actingAs($admin)->get(route('welcome.create-company'))
        ->assertOk()->assertSee('data-test="assistant-setup"', false)
        ->assertSee('data-test="onboarding-logout"', false);

    $admin->forceFill(['assistant_enabled' => false])->save();
    $this->actingAs($admin)->get(route('welcome.create-company'))
        ->assertOk()->assertDontSee('data-test="platform-assistant"', false);

    $admin->forceFill(['site_admin' => false, 'assistant_enabled' => true])->save();
    $this->actingAs($admin)->get(route('welcome.create-company'))
        ->assertOk()->assertDontSee('data-test="platform-assistant"', false);
});

it('resumes a private draft, skips in Arabic and creates the reviewed Saudi books only once', function () {
    $chat = Livewire::test('platform-assistant')
        ->assertSet('open', true)->assertSee('0%')
        ->call('send', 'مش معايا')
        ->assertSet('setup.step', 'name')
        ->call('send', 'شركة النور')
        ->call('send', 'SA')
        ->call('send', 'الرياض')
        ->assertSet('setup.step', 'legal_name');
    $score = $chat->instance()->guide->score();
    $chat->call('send', 'مش معايا')->assertSee($score.'%');
    expect($this->owner->fresh()->getRawOriginal('assistant_setup'))->not->toContain('شركة النور');
    $this->actingAs($this->owner->fresh());
    $chat = Livewire::test('platform-assistant')
        ->assertSet('setup.step', 'english_name')
        ->call('toggle')->assertSee('شركة النور')
        ->call('reviewSetup')
        ->call('editSetup', 'tax_number')->call('send', '123')->assertHasErrors('draft')
        ->call('send', '٣١٠١٢٣٤٥٦٧٨٩٠١٣')->assertHasNoErrors()
        ->call('editSetup', 'phone')->call('send', '+966 50 123 4567')
        ->call('editSetup', 'organization_type')->call('send', 'corporation')
        ->call('editSetup', 'industry')->call('send', 'retail')
        ->call('editSetup', 'fiscal_year_start_month')->call('send', '٧')
        ->call('editSetup', 'charges_tax')->call('send', 'yes')
        ->call('editSetup', 'start_date')->call('send', '2026-07-01')
        ->assertHasNoErrors()->assertSee('data-test="setup-confirm"', false);
    expect($this->owner->companies()->count())->toBe(0);
    $otherTab = Livewire::test('platform-assistant');
    $chat->call('confirmSetup')->assertHasNoErrors()->assertRedirect();
    $user = $this->owner->fresh();
    $company = $user->currentCompany;
    expect($company->name)->toBe('شركة النور')
        ->and($company->address_region)->toBe('01')
        ->and($company->currency_code)->toBe('SAR')
        ->and($company->timezone)->toBe('Asia/Riyadh')
        ->and($company->fiscal_year_start_month)->toBe(7)
        ->and($company->settings['setup']['start_date'])->toBe('2026-07-01')
        ->and($company->phone)->toBe('+966 50 123 4567')
        ->and($company->tax_number)->toBe('310123456789013')
        ->and($company->default_inventory_asset_account_id)->not->toBeNull()
        ->and($user->assistant_setup)->toBeNull()
        ->and($user->ownsCompany($company))->toBeTrue()
        ->and(Account::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBeGreaterThan(5)
        ->and(TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->value('registration_number'))->toBe($company->tax_number);
    $this->actingAs($user);
    Livewire::test('platform-assistant')->assertSet('open', true)->assertSee('تم تسجيل مؤسستك بنجاح');
    $otherTab->call('confirmSetup')->assertHasErrors('draft');
    expect($user->companies()->count())->toBe(1);
    Http::assertNothingSent();
});

it('does not count skipped fields or allow incomplete or stale confirmations', function () {
    $one = Livewire::test('platform-assistant');
    $two = Livewire::test('platform-assistant');
    $one->call('send', 'skip')->call('send', 'skip')->assertSee('0%')
        ->call('reviewSetup')->call('confirmSetup')->assertHasErrors('draft');
    $two->call('send', 'skip')->assertHasErrors('draft');
    expect($this->owner->companies()->exists())->toBeFalse();
});

it('reaches 100% only after all applicable fields are filled and clears incompatible details after a country correction', function () {
    $guide = new OrganizationSetup(OrganizationSetup::start(true));
    foreach ([
        'مش معايا', 'شركة النور', 'السعودية', '1', 'شركة النور للتجارة', 'Al Noor',
        'corporation', 'general', '0012345678', 'yes', '310123456789013', 'SAR', '١',
        '2026-01-01', 'Asia/Riyadh', 'طريق الملك', 'الرياض', '11111', '+966501234567',
        'office@example.org', 'https://example.org',
    ] as $answer) {
        $guide->answer($answer);
    }
    expect($guide->score())->toBe(100)
        ->and($guide->validated()['address_region'])->toBe('01');
    $guide->edit('address_country');
    $guide->answer('CA');
    expect($guide->state['values'])->not->toHaveKeys(['address_region', 'tax_number', 'company_registration_number', 'currency_code'])
        ->and($guide->score())->toBeLessThan(100);
});

it('does not combine details from certificates with different registration numbers', function () {
    $guide = new OrganizationSetup(OrganizationSetup::start(true));
    $guide->extract(['address_country' => 'GB', 'tax_number' => '123456789']);
    expect($guide->extract(['tax_number' => '987654321', 'email' => 'other@example.org']))->toBe(0)
        ->and($guide->state['values'])->not->toHaveKey('email');
});

it('extracts only allowed valid fields, reviews and corrects them without sending chat or replacing answers', function () {
    config(['services.openai.key' => 'test-key', 'services.openai.base_url' => 'https://api.openai.com/v1']);
    $result = fn (array $fields) => ['status' => 'completed', 'output' => [[
        'type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($fields)]],
    ]]];
    Http::fake(['api.openai.com/v1/chat/completions' => Http::response(setupResponse('answer', answers: [[
        'field' => 'name', 'value' => 'Corrected Ltd', 'quote' => 'Corrected Ltd', 'correction' => true,
    ]])), 'api.openai.com/v1/responses' => Http::sequence()
        ->push($result([
            'name' => 'Extracted Ltd', 'address_country' => 'GB', 'address_region' => 'ENG',
            'company_registration_number' => '1234567', 'tax_number' => '123 4567 89',
            'email' => 'invalid', 'currency_code' => 'USD', 'site_admin' => true,
        ]))
        ->push($result(['name' => 'Other', 'phone' => '+44 7700 900123']))]);
    Livewire::test('platform-assistant')
        ->set('certificate', UploadedFile::fake()->create('vat.pdf', 55, 'application/pdf'))
        ->assertHasNoErrors()->assertSet('setup.step', 'review')->assertSee('Extracted Ltd')
        ->assertSet('setup.values.tax_number', 'GB123456789')
        ->assertSet('setup.values.company_registration_number', '01234567')
        ->assertSet('setup.values.email', null)->assertSet('setup.values.currency_code', null)
        ->call('editSetup', 'name')->call('send', 'Corrected Ltd')
        ->set('certificate', UploadedFile::fake()->create('registry.png', 66, 'image/png'))
        ->assertHasNoErrors()->assertSee('Corrected Ltd')->assertSee('+44 7700 900123')
        ->call('continueSetup')->assertSet('setup.step', 'legal_name')
        ->call('reviewSetup')->call('confirmSetup')->assertHasNoErrors()->assertRedirect();
    $company = $this->owner->fresh()->currentCompany;
    expect($company->name)->toBe('Corrected Ltd')->and($company->currency_code)->toBe('GBP')
        ->and($company->company_registration_number)->toBe('01234567')
        ->and($this->owner->fresh()->site_admin)->toBeFalse()
        ->and(Attachment::withoutGlobalScopes()->where('company_id', $company->id)->pluck('original_filename')->sort()->values()->all())
        ->toBe(['registry.png', 'vat.pdf']);
    Http::assertSentCount(3);
    foreach (['input_file', 'input_image'] as $type) {
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/responses')
            && $request['input'][0]['content'][0]['type'] === $type
            && $request['store'] === false && ! str_contains($request->body(), 'Corrected Ltd'));
    }
});

it('treats the Arabic certificate request as a conversation, reads mid-step and remembers the result', function () {
    $guide = new OrganizationSetup(OrganizationSetup::start(true));
    $guide->applyAnswers(['name' => 'شركة تدريب', 'address_country' => 'SA', 'address_region' => '01', 'charges_tax' => 'yes']);
    $guide->edit('tax_number');
    $this->owner->forceFill(['assistant_setup' => $guide->state])->save();
    $this->actingAs($this->owner->fresh());
    config(['services.openai.key' => 'test-key', 'services.openai.base_url' => 'https://api.openai.com/v1']);
    Http::fake([
        '*/chat/completions' => Http::sequence()
            ->push(setupResponse('certificate', field: 'tax_number'))
            ->push(setupResponse('certificate', field: 'tax_number')),
        '*/responses' => Http::response(['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"tax_number":"310123456789013"}']],
        ]]]),
    ]);
    $chat = Livewire::test('platform-assistant')->assertSee('setup-certificate')
        ->set('draft', 'ممكن تاخده من الشهادة')->call('send')
        ->assertHasNoErrors()->assertSet('setup.step', 'tax_number')->assertSet('showAttachment', true)
        ->assertSee('ارفع صورة واضحة')->assertSee('١٥ رقم')
        ->assertSet('setup.values.tax_number', null)
        ->set('certificate', UploadedFile::fake()->create('vat.pdf', 80, 'application/pdf'))
        ->assertHasNoErrors()->assertSet('setup.values.tax_number', '310123456789013')
        ->assertSet('setup.step', 'legal_name')->assertSee('310123456789013');
    $chat->call('send', 'طب الرقم اللي طلعته من الشهادة كان كام؟')
        ->assertSet('setup.step', 'legal_name')->assertSet('showAttachment', false);
    expect(last($chat->get('setupTurns'))['content'])->toContain('310123456789013');
    Http::assertSentCount(3);
});

it('understands several facts and follow ups without losing the current prompt or mixing in invented data', function () {
    config(['services.openai.key' => 'test-key']);
    Http::fake(['*/chat/completions' => Http::sequence()
        ->push(setupResponse('answer', 'تمام، نكمّل.', [
            ['field' => 'address_region', 'value' => '01', 'quote' => 'الرياض', 'correction' => false],
            ['field' => 'name', 'value' => 'مدرج العلم', 'quote' => 'مدرج العلم', 'correction' => false],
            ['field' => 'address_country', 'value' => 'SA', 'quote' => 'السعودية', 'correction' => false],
        ]))
        ->push(setupResponse('help', 'الاسم القانوني هو اللي مكتوب في السجل التجاري.'))
        ->push(setupResponse('same_name'))
        ->push(setupResponse('answer', 'تمام', [['field' => 'tax_number', 'value' => '310111111111111', 'quote' => 'الرقم', 'correction' => false]]))
        ->push(setupResponse('answer', 'تمام', [['field' => 'phone', 'value' => '+966501111111', 'quote' => '+966501111111', 'correction' => false]]))
        ->push(setupResponse('review'))]);
    Livewire::test('platform-assistant')
        ->call('send', 'اسمنا مدرج العلم في الرياض في السعودية')
        ->assertSet('setup.step', 'legal_name')->assertSet('setup.values.address_region', '01')
        ->call('send', 'يعني إيه قانوني؟')->assertSee('اللي مكتوب في السجل التجاري')
        ->assertSet('setup.step', 'legal_name')->assertSet('setup.values.legal_name', null)
        ->call('send', 'هو هو زي ما قلتلك فوق')->assertSet('setup.values.legal_name', 'مدرج العلم')
        ->call('send', 'الرقم مش فاكره')->assertSet('setup.values.tax_number', null)
        ->call('send', 'استنى خد التليفون الأول +966501111111')
        ->assertSet('setup.step', 'english_name')->assertSet('setup.values.phone', '+966501111111')
        ->call('send', 'سجل الشركة خلاص')->assertSet('setup.step', 'review')->assertSee('setup-answer');
    expect($this->owner->companies()->count())->toBe(0);
    Http::assertSent(function (Request $request) {
        $messages = $request['messages'];

        return last($messages)['content'] === 'هو هو زي ما قلتلك فوق'
            && str_contains($messages[0]['content'], 'مدرج العلم')
            && str_contains($messages[count($messages) - 2]['content'], 'الاسم القانوني')
            && $request['response_format']['type'] === 'json_schema';
    });
});

it('keeps questions out of unrestricted name fields during service failures and allows explicit manual input', function () {
    config(['services.openai.key' => 'test-key']);
    Http::fake(['*' => Http::response([], 503)]);
    Livewire::test('platform-assistant')->call('send', 'skip')
        ->call('send', 'فين الفواتير؟')->assertSee('المبيعات')->assertSet('setup.step', 'name')
        ->call('send', 'خليك معايا خطوة خطوة')->assertSet('setup.values.name', null)
        ->call('send', 'مؤسسة النور')->assertSet('setup.values.name', null)
        ->call('useManualValue')->assertSet('setup.values.name', 'مؤسسة النور');
});

it('rejects invalid uploads and keeps manual entry available after extraction failure', function () {
    config(['services.openai.key' => 'test-key']);
    Http::fake(['*' => Http::response([], 503)]);
    Livewire::test('platform-assistant')
        ->set('certificate', UploadedFile::fake()->create('text.txt', 10, 'text/plain'))->assertHasErrors('certificate')
        ->set('certificate', UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf'))->assertHasErrors('certificate')
        ->set('certificate', UploadedFile::fake()->create('tax.pdf', 10, 'application/pdf'))->assertHasErrors('certificate')
        ->call('send', 'مش معايا')->assertHasNoErrors()->assertSet('setup.step', 'name');
    Http::assertSentCount(1);
});

it('allows a site admin to reset a login before membership without enabling disabled chat', function () {
    $admin = User::factory()->siteAdmin()->create();
    $this->actingAs($admin);
    Livewire::test('pages::admin.users')
        ->assertSee('assistant-factory-reset')->call('toggleAssistant', $this->owner->id)
        ->call('resetAssistant', $this->owner->id)->assertHasNoErrors();
    $user = $this->owner->fresh();
    expect($user->assistant_enabled)->toBeFalse()
        ->and($user->assistant_generation)->toBe(1)
        ->and($user->assistant_setup)->toBe(OrganizationSetup::start(true));
    Livewire::test('pages::users.index', ['company' => $admin->currentCompany])
        ->call('resetAssistant', $user->id)->assertHasNoErrors();
    expect($user->fresh()->assistant_generation)->toBe(2);
});

it('retires paused drafts when the standard wizard finishes', function () {
    Livewire::test('platform-assistant')->call('send', 'skip')->call('send', 'Paused')->call('switchGuide');
    $this->actingAs($this->owner->fresh());
    Livewire::test('pages::welcome.setup-wizard')
        ->set('companyName', 'Standard')
        ->set('country', 'US')->set('region', 'WA')->set('currency', 'USD')
        ->call('createCompany')->assertHasNoErrors()->assertRedirect();
    expect($this->owner->fresh()->assistant_setup)->toBeNull();
});

it('blocks a disabled assistant on an already open registration form', function () {
    $chat = Livewire::test('platform-assistant')->call('send', 'skip');
    $this->actingAs($this->owner->fresh()->forceFill(['assistant_enabled' => false]));
    $chat->call('send', 'Hidden')->assertForbidden();
    expect($this->owner->fresh()->assistant_setup['values'])->toBeEmpty();
});

it('invalidates old chats on reset without editing the member’s existing company', function () {
    $admin = User::factory()->siteAdmin()->create();
    $company = $admin->currentCompany;
    $company->members()->attach($this->owner, ['role' => CompanyRole::Accountant->value]);
    $old = Livewire::test('platform-assistant')->call('send', 'old message')->call('reply');
    $this->actingAs($admin);
    Livewire::test('pages::users.index', ['company' => $company])
        ->call('resetAssistant', $this->owner->id)->assertHasNoErrors();
    $this->actingAs($this->owner->fresh());
    $old->call('send', 'stale')->assertStatus(419);
    Livewire::test('platform-assistant')->assertSet('open', true)->assertSet('setup.first', false)
        ->assertSet('setup.step', 'documents')->call('switchGuide')->assertDontSee('old message');
    expect(Company::findOrFail($company->id)->name)->toBe($company->name)
        ->and($this->owner->companies()->count())->toBe(1);
    Livewire::test('pages::admin.users')->assertNotFound();
});
