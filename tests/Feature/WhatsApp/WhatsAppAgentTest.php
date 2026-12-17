<?php

use App\Enums\CompanyRole;
use App\Jobs\WhatsApp\ProcessWhatsAppMessage;
use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppConversation;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

it('verifies a WhatsApp subscription only with the company token', function () {
    config(['whatsapp.enabled' => true]);

    $company = Company::factory()->create();
    WhatsAppChannel::query()->create([
        'company_id' => $company->id,
        'enabled' => true,
        'phone_number_id' => '123456789012345',
        'verify_token' => 'secret-verification-token',
        'app_secret' => 'app-secret',
        'access_token' => 'access-token',
        'mode' => 'read_only',
    ]);

    $this->get(route('whatsapp.verify', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => 'secret-verification-token',
        'hub.challenge' => 'meta-challenge',
    ]))->assertOk()->assertSeeText('meta-challenge');

    $this->get(route('whatsapp.verify', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => 'wrong-token',
        'hub.challenge' => 'meta-challenge',
    ]))->assertForbidden();
});

it('rejects an unsigned WhatsApp webhook', function () {
    config(['whatsapp.enabled' => true]);

    $company = Company::factory()->create();
    WhatsAppChannel::query()->create([
        'company_id' => $company->id,
        'enabled' => true,
        'phone_number_id' => '123456789012345',
        'app_secret' => 'app-secret',
        'access_token' => 'access-token',
        'mode' => 'read_only',
    ]);

    $this->postJson(route('whatsapp.webhook'), [
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '123456789012345'],
                    'messages' => [[
                        'id' => 'wamid-unsigned',
                        'from' => '201001234567',
                        'text' => ['body' => 'What is the balance?'],
                    ]],
                ],
            ]],
        ]],
    ], ['X-Hub-Signature-256' => 'sha256=wrong'])->assertForbidden();
});

it('accepts a signed message from a linked company member and queues it', function () {
    config(['whatsapp.enabled' => true]);
    Queue::fake();

    $user = User::factory()->create(['phone' => '+20 100 123 4567']);
    $company = Company::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    WhatsAppChannel::query()->create([
        'company_id' => $company->id,
        'enabled' => true,
        'phone_number_id' => '123456789012345',
        'app_secret' => 'app-secret',
        'access_token' => 'access-token',
        'verify_token' => 'secret-verification-token',
        'mode' => 'read_only',
        'daily_limit' => 100,
    ]);

    $payload = [
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '123456789012345'],
                    'messages' => [[
                        'id' => 'wamid-signed-1',
                        'from' => '201001234567',
                        'text' => ['body' => 'Show latest invoices'],
                    ]],
                ],
            ]],
        ]],
    ];

    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $body, 'app-secret');

    $this->withBody($body)
        ->withHeaders(['X-Hub-Signature-256' => $signature, 'Content-Type' => 'application/json'])
        ->post(route('whatsapp.webhook'))
        ->assertOk()
        ->assertJson(['received' => true]);

    $this->assertDatabaseHas('whatsapp_conversations', [
        'company_id' => $company->id,
        'user_id' => $user->id,
        'wa_id' => '201001234567',
    ]);

    Queue::assertPushed(ProcessWhatsAppMessage::class);
});

it('does not expose or enable WhatsApp without server activation', function () {
    config(['whatsapp.enabled' => false]);

    $user = User::factory()->create();
    $company = Company::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($user);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->assertSee('WhatsApp agent')
        ->assertSee('The site operator has not enabled WhatsApp on this server');
});
