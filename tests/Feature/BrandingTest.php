<?php

use App\Models\User;
use App\Support\Legal\LegalDocuments;

test('the login screen uses the marketing-aligned cloud layout', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
    $response->assertSee('/logo/mizan-logo-dark.png', false);
    $response->assertSee('/logo/mizan-logo.png', false);
    $response->assertSee('mizan-auth-cloud', false);
    $response->assertSee('mizan-auth-cloud__brand-panel', false);
    $response->assertSee('data-test="language-switcher"', false);
    $response->assertDontSee('/images/auth-login-bg.jpg', false);
});

test('a deployment can point the login logo somewhere else', function () {
    config([
        'brand.logo' => '/storage/brand/logo.png',
        'brand.logo_dark' => '/storage/brand/logo-dark.png',
    ]);

    $response = $this->get(route('login'));

    $response->assertOk();
    $response->assertSee('/storage/brand/logo-dark.png', false);
    $response->assertSee('/storage/brand/logo.png', false);
    $response->assertDontSee('/logo/mizan-logo-dark.png', false);
});

test('login falls back to the light logo when no dark mark is configured', function () {
    config([
        'brand.logo' => '/storage/brand/logo.png',
        'brand.logo_dark' => null,
    ]);

    $response = $this->get(route('login'));

    $response->assertOk();
    $response->assertSee('/storage/brand/logo.png', false);
});

test('the browser tab follows the app name', function () {
    config(['app.name' => 'Alternatives']);

    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Alternatives</title>', false);
});

test('the footer names the configured operator', function () {
    config(['brand.footer.owner' => 'Cedar Point Holdings Limited']);

    $this
        ->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSeeText('Cedar Point Holdings Limited')
        ->assertDontSeeText('Local Foundry Inc.');
});

test('the project links can be dropped, keeping the version', function () {
    config(['brand.footer.project_links' => false]);

    $version = (string) config('version.app');

    $response = $this
        ->actingAs(User::factory()->create())
        ->get(route('dashboard'));

    $response->assertOk();
    $response->assertSeeText('v'.$version);
    $response->assertDontSeeText('AGPL-3.0');
    $response->assertDontSee('https://github.com/lineledger/lineledger', false);
    $response->assertDontSee('/legal', false);
});

test('the country switcher shows on the sibling deployments', function () {
    config(['app.app_urls' => [
        'CA' => 'https://books.lineledger.ca',
        'US' => 'https://books.lineledger.com',
        'GB' => 'https://books.lineledger.co.uk',
    ]]);

    $this->get('https://books.lineledger.ca/login')
        ->assertOk()
        ->assertSee('geoBanner(', false)
        // @js() escapes the slashes, so match the host rather than the URL.
        ->assertSee('books.lineledger.com', false)
        ->assertSee('books.lineledger.co.uk', false);
});

test('the country switcher stays off a self-hosted domain', function () {
    config(['app.app_urls' => [
        'CA' => 'https://books.lineledger.ca',
        'US' => 'https://books.lineledger.com',
        'GB' => 'https://books.lineledger.co.uk',
    ]]);

    $this->get('https://ledger.example.test/login')
        ->assertOk()
        ->assertDontSee('geoBanner(', false);
});

test('an explicit region does not bring the country switcher back', function () {
    config([
        'app.region' => 'CA',
        'app.app_urls' => [
            'CA' => 'https://books.lineledger.ca',
            'US' => 'https://books.lineledger.com',
            'GB' => 'https://books.lineledger.co.uk',
        ],
    ]);

    $this->get('https://ledger.example.test/login')
        ->assertOk()
        ->assertDontSee('geoBanner(', false);
});

test('the country switcher leaves out a twin that is not live yet', function () {
    config(['app.app_urls' => [
        'CA' => 'https://books.lineledger.ca',
        'US' => 'https://books.lineledger.com',
        'GB' => '',
    ]]);

    $this->get('https://books.lineledger.ca/login')
        ->assertOk()
        ->assertSee('United States', false)
        ->assertDontSee('United Kingdom', false);
});

test('a region without a live marketing site links its legal pages to the US site', function () {
    config([
        'app.region' => 'GB',
        'app.marketing_urls' => [
            'CA' => 'https://lineledger.ca',
            'US' => 'https://lineledger.com',
            'GB' => '',
        ],
    ]);

    expect(app(LegalDocuments::class)->marketingBaseUrl())->toBe('https://lineledger.com');
});
