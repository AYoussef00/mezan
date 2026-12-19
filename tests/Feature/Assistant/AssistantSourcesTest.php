<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Support\Assistant\AssistantSources;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('uses the real product handbook to answer broad questions and never exposes its source', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    config(['services.openai.key' => 'test-key', 'assistant.min_reply_ms' => 0]);
    Http::preventStrayRequests();
    Http::fake(['*/chat/completions' => Http::sequence()
        ->push(['choices' => [['message' => ['tool_calls' => [[
            'id' => 'guide', 'type' => 'function', 'function' => [
                'name' => 'read_handbook', 'arguments' => '{"topic":"customers","query":"invoice"}',
            ],
        ]]]]]])
        ->push(['choices' => [['message' => ['content' => 'ابدأ من شاشة الفواتير.']]]])]);
    Livewire::test('platform-assistant')->call('send', 'فاتورة لعميل جديد، أبدأ منين؟')
        ->call('reply')->assertSee('ابدأ من شاشة الفواتير');
    Http::assertSentCount(2);
    Http::assertSent(function (Request $request) {
        $tool = last($request['messages']);

        return $tool['role'] === 'tool' && $tool['tool_call_id'] === 'guide'
            && str_contains($tool['content'], 'Create and send an invoice')
            && ! str_contains($tool['content'], '<?php');
    });
});

it('scopes record lookup to membership and permissions even if the model requests a different company', function () {
    $user = User::factory()->create();
    $company = Company::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Custom->value, 'sections' => ['customers']]);
    Contact::factory()->create(['company_id' => $company->id, 'display_name' => 'Visible customer', 'is_customer' => true]);
    Contact::factory()->create(['company_id' => $user->currentCompany->id, 'display_name' => 'Hidden customer', 'is_customer' => true]);
    $sources = new AssistantSources($user, $company);
    expect($sources->read('lookup', ['topic' => 'customers', 'query' => 'customer', 'company_id' => $user->currentCompany->id]))
        ->toContain('Visible customer')->not->toContain('Hidden customer');
    foreach (['bills', 'vendors', 'accounts', 'organization', 'profit', 'arbitrary'] as $topic) {
        expect($sources->read('lookup', ['topic' => $topic]))->toBe('Unavailable');
    }
    expect($sources->read('read_handbook', ['topic' => 'site-administration']))->toBe('Unavailable');
    $company->members()->detach($user);
    expect($sources->read('lookup', ['topic' => 'customers']))->toBe('Unavailable');
});

it('uses ledger totals, reconciled balances and the real company checklist', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $company = $user->currentCompany;
    app()->instance('current_company', $company);
    $invoice = overpaymentInvoice(Contact::factory()->customer()->create(), 10000, '2026-06-30');
    $invoice->forceFill(['reconciled_cents' => 2500])->save();
    $sources = new AssistantSources($user, $company);
    $lookup = fn ($topic, $query = '') => json_decode($sources->read('lookup', compact('topic', 'query')), true, flags: JSON_THROW_ON_ERROR);

    expect($lookup('invoices', $invoice->invoice_no)[0]['outstanding_cents'])->toBe(7500)
        ->and($lookup('bills'))->toBe([])
        ->and($lookup('profit', '2026-06-01/2026-06-30')['net_cents'])->toBe(10000)
        ->and($lookup('profit', '2026-07-01/2026-06-30'))->toHaveKey('error')
        ->and($lookup('organization')['missing_setup_steps'])->toContain(__('Legal name'))->not->toContain(__('Customers'));
});

it('answers the current organization tax number from the signed-in profile', function () {
    $user = User::factory()->create(['locale' => 'ar']);
    $this->actingAs($user);
    $user->currentCompany->update(['tax_number' => '311456789100003', 'legal_name' => 'شركة الاختبار']);
    config(['services.openai.key' => 'test-key', 'assistant.min_reply_ms' => 0]);
    Http::preventStrayRequests();
    Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'الرقم الضريبي 311456789100003.']]]])]);

    Livewire::test('platform-assistant')
        ->call('send', 'الرقم الضريبي بتاع الشركة كام؟')
        ->call('reply')
        ->assertSee('311456789100003');

    Http::assertSent(fn (Request $request) => str_contains($request['messages'][0]['content'], 'Tax number: 311456789100003')
        && str_contains($request['messages'][0]['content'], 'Sales → Invoices'));
});

it('does not carry a conversation over to another company', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    config(['services.openai.key' => null, 'assistant.min_reply_ms' => 0]);
    Livewire::test('platform-assistant')->call('send', 'private chat one')->call('reply');
    Livewire::test('platform-assistant')->call('toggle')->assertSee('private chat one');
    $company = Company::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $company);
    Livewire::test('platform-assistant')->call('toggle')->assertDontSee('private chat one');
});
