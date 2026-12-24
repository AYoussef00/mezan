<?php

use App\Actions\Companies\CreateCompany;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\ZatcaEnvironment;
use App\Models\Company;
use App\Models\User;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaOnboarding;
use App\Support\Statutory\StatutoryAccountsProfile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Any stored device identity, complete or partial, is protected unless it is
| positively a Simulation identity issued through onboarding: whatever the
| stored environment says, and whichever code writes company settings.
*/

/**
 * Store ZATCA settings below the settings API, as legacy, corrupted or
 * imported data would arrive.
 *
 * @param  array<string, mixed>  $zatca
 */
function ipStore(Company $company, array $zatca): Company
{
    $settings = (array) (json_decode((string) DB::table('companies')->where('id', $company->id)->value('settings'), true) ?? []);
    $settings['zatca'] = $zatca;
    DB::table('companies')->where('id', $company->id)->update(['settings' => json_encode($settings)]);

    return $company->fresh();
}

function ipRaw(Company $company): string
{
    return (string) DB::table('companies')->where('id', $company->id)->value('settings');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ipIdentity(array $overrides = []): array
{
    return array_merge([
        'enabled' => true,
        'seller_name' => 'MEZAN Saudi LLC',
        'egs_serial' => 'EGS-PROD',
        'csid' => base64_encode('production-csid'),
        'secret_encrypted' => Crypt::encryptString('production-secret'),
        'certificate' => chainTestKeys()['certificate'],
        'private_key_encrypted' => Crypt::encryptString(chainTestKeys()['private_key']),
        'production_request_id' => '7001',
        'connected_at' => '2026-01-01T00:00:00+03:00',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $zatca
 */
function ipFingerprint(array $zatca): ?string
{
    return (new ReflectionMethod(ZatcaCompanySettings::class, 'credentialsFingerprint'))->invoke(null, $zatca);
}

function ipCertificateToken(): string
{
    return base64_encode((string) preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', chainTestKeys()['certificate']));
}

/**
 * Every ordinary way to change or remove the identity, the environment
 * included, must be refused and leave the stored settings byte-identical.
 */
function ipExpectFullyProtected(Company $company): void
{
    $raw = ipRaw($company);
    $settings = ZatcaCompanySettings::for($company);
    $onboarding = app(ZatcaOnboarding::class);

    expect($settings->hasProtectedIdentity())->toBeTrue();
    expect(fn () => $onboarding->createDevice($company))->toThrow(RuntimeException::class);
    expect(fn () => $onboarding->disconnect($company))->toThrow(RuntimeException::class);

    $stored = $settings->all();
    foreach (['simulation', 'production', null, 'PRODUCTION'] as $environment) {
        if (($stored['environment'] ?? null) === $environment) {
            continue;
        }
        expect(fn () => $settings->merge(['environment' => $environment]))->toThrow(RuntimeException::class);
    }

    foreach ([
        ['csr' => null, 'private_key_encrypted' => null],
        ['csid' => null], ['csid' => 'replacement'],
        ['secret' => 'replacement'], ['secret_encrypted' => null],
        ['certificate' => null], ['certificate' => 'replacement'],
        ['private_key' => 'replacement'], ['private_key_encrypted' => null],
        ['egs_serial' => 'EGS-REPLACEMENT'], ['egs_serial' => null],
        ['production_request_id' => null], ['production_request_id' => '1'],
        ['manual_credentials' => null], ['manual_credentials' => true],
        ['csr' => 'replacement'],
    ] as $state) {
        $changes = array_filter($state, fn ($value, $key) => ($stored[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            continue;
        }
        expect(fn () => $settings->merge($state))->toThrow(RuntimeException::class);
    }

    expect(ipRaw($company))->toBe($raw);
}

beforeEach(function () {
    Storage::fake(config('zatca.xml_disk'));
    config(['zatca.enabled' => true]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// 1. Complete identities, whatever the stored environment says

it('protects a complete identity in every environment state that is not a positively issued Simulation one', function (Closure $state) {
    $company = ipStore(chainTestCompany(), $state(ipIdentity()));

    ipExpectFullyProtected($company);
})->with([
    'stored production' => [fn (array $id) => $id + ['environment' => 'production']],
    'stored simulation, never stamped' => [fn (array $id) => $id + ['environment' => 'simulation']],
    'environment missing' => [fn (array $id) => $id],
    'environment null' => [fn (array $id) => $id + ['environment' => null]],
    'invalid environment' => [fn (array $id) => $id + ['environment' => 'PRODUCTION']],
    'padded environment' => [fn (array $id) => $id + ['environment' => ' simulation']],
    'non-string environment' => [fn (array $id) => $id + ['environment' => ['simulation']]],
    'simulation stamp, production environment' => [fn (array $id) => $id + ['environment' => 'production', 'credentials_environment' => 'simulation', 'credentials_fingerprint' => ipFingerprint($id)]],
    'production stamp, simulation environment' => [fn (array $id) => $id + ['environment' => 'simulation', 'credentials_environment' => 'production', 'credentials_fingerprint' => ipFingerprint($id)]],
    'simulation stamp for other credentials' => [fn (array $id) => $id + ['environment' => 'simulation', 'credentials_environment' => 'simulation', 'credentials_fingerprint' => ipFingerprint(['csid' => 'other'] + $id)]],
    'simulation stamp without fingerprint' => [fn (array $id) => $id + ['environment' => 'simulation', 'credentials_environment' => 'simulation']],
    'simulation stamp on manual credentials' => [fn (array $id) => $id + ['environment' => 'simulation', 'manual_credentials' => true, 'credentials_environment' => 'simulation', 'credentials_fingerprint' => ipFingerprint($id)]],
    'garbage stamp' => [fn (array $id) => $id + ['environment' => 'simulation', 'credentials_environment' => ['simulation'], 'credentials_fingerprint' => 42]],
]);

// 2. Partial identities

it('protects any partial identity material', function (array $material, ?string $environment) {
    $zatca = $material + ['seller_name' => 'MEZAN Saudi LLC'];
    if ($environment !== null) {
        $zatca['environment'] = $environment;
    }
    $company = ipStore(chainTestCompany(), $zatca);

    ipExpectFullyProtected($company);
})->with([
    'CSID only' => [['csid' => 'production-csid']],
    'certificate only' => [['certificate' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n"]],
    'secret only' => [['secret_encrypted' => 'eyJpdiI6ImNpcGhlcnRleHQifQ==']],
    'request id only' => [['production_request_id' => '7001']],
    'manual flag only' => [['manual_credentials' => true]],
    'private key without its CSR' => [['private_key_encrypted' => 'eyJpdiI6ImNpcGhlcnRleHQifQ==', 'egs_serial' => 'EGS-PROD']],
    'everything but the certificate' => [['csid' => 'production-csid', 'secret_encrypted' => 'eyJpdiI6InMifQ==', 'private_key_encrypted' => 'eyJpdiI6ImsifQ==']],
])->with([
    'simulation' => 'simulation',
    'missing environment' => null,
    'production' => 'production',
]);

it('does not treat an onboarding draft (key with its CSR, no CSID) as an identity', function () {
    $company = ipStore(chainTestCompany(), [
        'environment' => 'simulation',
        'egs_serial' => 'EGS-DRAFT',
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nDRAFT\n-----END CERTIFICATE REQUEST-----\n",
        'private_key_encrypted' => Crypt::encryptString(chainTestKeys()['private_key']),
        'compliance_csid' => 'compliance-csid',
    ]);

    expect(ZatcaCompanySettings::for($company)->hasProtectedIdentity())->toBeFalse();

    app(ZatcaOnboarding::class)->disconnect($company);
    ZatcaCompanySettings::for($company->fresh())->merge(['environment' => 'production']);

    expect(ZatcaCompanySettings::for($company->fresh())->all())
        ->toMatchArray(['environment' => 'production', 'csr' => null, 'private_key_encrypted' => null]);
});

// 3. The issuance stamp

it('reserves the issuance stamp for onboarding', function () {
    $settings = ZatcaCompanySettings::for(chainTestCompany());

    expect(fn () => $settings->merge(['credentials_environment' => 'simulation']))->toThrow(LogicException::class)
        ->and(fn () => $settings->merge(['credentials_fingerprint' => 'x']))->toThrow(LogicException::class);
});

it('treats manually entered credentials as protected, in every environment', function (string $environment) {
    $company = ipStore(chainTestCompany(), ['environment' => $environment, 'seller_name' => 'MEZAN Saudi LLC', 'profile_confirmed' => true]);
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);
    app()->instance('current_company', $company);

    Livewire::test('pages::settings.zatca', ['company' => $company])
        ->set('manual_csid', base64_encode('manual-csid'))
        ->set('manual_secret', 'manual-secret')
        ->set('manual_certificate', chainTestKeys()['certificate'])
        ->set('manual_private_key', chainTestKeys()['private_key'])
        ->call('saveManualCredentials')
        ->assertSet('lastError', null);

    $settings = ZatcaCompanySettings::for($company->fresh());
    expect($settings->all()['manual_credentials'])->toBeTrue()
        ->and($settings->all()['credentials_environment'] ?? null)->toBeNull();

    ipExpectFullyProtected($company->fresh());
})->with(['simulation', 'production']);

it('stamps and then resets a genuine faked Simulation onboarding', function () {
    $company = chainTestCompany();
    $onboarding = app(ZatcaOnboarding::class);
    $onboarding->disconnect($company);

    ZatcaCompanySettings::for($company->fresh())->merge([
        'egs_serial' => 'EGS-SIM-2',
        'private_key' => chainTestKeys()['private_key'],
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nSIM\n-----END CERTIFICATE REQUEST-----\n",
    ]);

    Http::fake([
        '*/compliance' => Http::response(['requestID' => 555, 'binarySecurityToken' => base64_encode('compliance-token'), 'secret' => 'compliance-secret']),
        '*/production/csids' => Http::response(['requestID' => 556, 'binarySecurityToken' => ipCertificateToken(), 'secret' => 'simulation-production-secret']),
    ]);

    $onboarding->issueComplianceCsid($company->fresh(), '123456');
    $onboarding->issueProductionCsid($company->fresh());

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://gw-fatoora.zatca.gov.sa/e-invoicing/simulation/'));

    $settings = ZatcaCompanySettings::for($company->fresh());
    expect($settings->all()['credentials_environment'])->toBe('simulation')
        ->and($settings->all()['credentials_fingerprint'])->toBe(ipFingerprint($settings->all()))
        ->and($settings->hasProductionCredentials())->toBeTrue()
        ->and($settings->hasProtectedIdentity())->toBeFalse();

    // Its environment still cannot be switched while it is connected.
    expect(fn () => $settings->merge(['environment' => 'production']))->toThrow(RuntimeException::class);

    // Reset and go live.
    $onboarding->disconnect($company->fresh());
    ZatcaCompanySettings::for($company->fresh())->merge(['environment' => 'production']);

    $after = ZatcaCompanySettings::for($company->fresh());
    expect($after->hasProductionCredentials())->toBeFalse()
        ->and($after->environment())->toBe(ZatcaEnvironment::Production)
        ->and($after->all()['credentials_environment'])->toBeNull()
        ->and($after->all()['credentials_fingerprint'])->toBeNull();
});

it('does not stamp credentials issued while the stored environment is not exactly simulation', function () {
    $company = ipStore(chainTestCompany(), [
        'environment' => 'Simulation ',
        'seller_name' => 'MEZAN Saudi LLC',
        'egs_serial' => 'EGS-ODD',
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nODD\n-----END CERTIFICATE REQUEST-----\n",
        'private_key_encrypted' => Crypt::encryptString(chainTestKeys()['private_key']),
        'compliance_csid' => base64_encode('compliance-token'),
        'compliance_secret_encrypted' => Crypt::encryptString('compliance-secret'),
        'compliance_request_id' => '555',
    ]);
    Http::fake(['*/production/csids' => Http::response(['requestID' => 556, 'binarySecurityToken' => ipCertificateToken(), 'secret' => 'production-secret'])]);

    app(ZatcaOnboarding::class)->issueProductionCsid($company);

    $settings = ZatcaCompanySettings::for($company->fresh());
    expect($settings->all()['credentials_environment'])->toBeNull()
        ->and($settings->hasProtectedIdentity())->toBeTrue();
});

it('protects a stamped Simulation identity once its credentials no longer match the stamp', function () {
    $company = chainTestCompany();
    expect(ZatcaCompanySettings::for($company)->hasProtectedIdentity())->toBeFalse();

    ZatcaCompanySettings::for($company)->merge(['certificate' => "-----BEGIN CERTIFICATE-----\nOTHER\n-----END CERTIFICATE-----\n"]);

    ipExpectFullyProtected($company->fresh());
});

it('never refuses settings that are not the identity', function () {
    $company = ipStore(chainTestCompany(), ipIdentity(['environment' => 'simulation']));

    ZatcaCompanySettings::for($company)->merge(['enabled' => false, 'branch_name' => 'Jeddah', 'compliance_checks' => []]);

    expect(ZatcaCompanySettings::for($company->fresh())->all())->toMatchArray(['enabled' => false, 'branch_name' => 'Jeddah'])
        ->and(ZatcaCompanySettings::for($company->fresh())->hasProtectedIdentity())->toBeTrue();
});

it('shows the retire form and refuses every page reset for a protected identity stored under Simulation', function () {
    $company = ipStore(chainTestCompany(), ipIdentity(['environment' => 'simulation']));
    $raw = ipRaw($company);
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);
    app()->instance('current_company', $company);

    $page = Livewire::test('pages::settings.zatca', ['company' => $company])
        ->assertSeeHtml('data-test="zatca-retire-device"');

    $page->call('startOver')->assertSet('lastError', fn ($error) => filled($error));
    $page->call('startOver', 'production')->assertSet('lastError', fn ($error) => filled($error));
    $page->call('backToDevice')->assertSet('lastError', fn ($error) => filled($error));
    $page->set('environment', 'production')->call('createDevice')->assertSet('lastError', fn ($error) => filled($error));
    $page->set('manual_csid', 'x')->set('manual_secret', 'y')->set('manual_certificate', 'z')->set('manual_private_key', 'k')
        ->call('saveManualCredentials')->assertSet('lastError', fn ($error) => filled($error));

    expect(ipRaw($company))->toBe($raw);
});

it('hides the retire form for a positively issued Simulation identity', function () {
    $company = chainTestCompany();
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);
    app()->instance('current_company', $company);

    Livewire::test('pages::settings.zatca', ['company' => $company])
        ->assertDontSeeHtml('data-test="zatca-retire-device"');
});

// 4. Whole-settings writers

dataset('settings writers', [
    'setOnboardingState' => [fn (Company $c) => $c->setOnboardingState(['dismissed' => true]), 'onboarding.dismissed', true],
    'setInsightsState' => [fn (Company $c) => $c->setInsightsState(['ai_narration' => true]), 'insights.ai_narration', true],
    'setReconciliationDefaults' => [fn (Company $c) => $c->setReconciliationDefaults(7, ['interest_account_id' => 9]), 'reconciliation.defaults.7.interest_account_id', 9],
    'setInboxState' => [fn (Company $c) => $c->setInboxState(['ocr_enabled' => true]), 'inbox.ocr_enabled', true],
    'setMcpState' => [fn (Company $c) => $c->setMcpState(['agentic_writes' => true]), 'mcp.agentic_writes', true],
    'StatutoryAccountsProfile::save' => [fn (Company $c) => StatutoryAccountsProfile::forCompany($c)->save($c), 'statutory_accounts', fn ($value) => is_array($value) && $value !== []],
    'company edit page update()' => [fn (Company $c) => $c->update(['settings' => array_merge($c->settings ?? [], ['social' => ['x' => 'mezan']])]), 'social.x', 'mezan'],
    'save carrying an edited ZATCA subtree' => [function (Company $c) {
        $settings = $c->settings;
        $settings['zatca'] = ['environment' => 'simulation', 'csid' => 'forged'];
        $settings['setup'] = ['charges_tax' => true];
        $c->forceFill(['settings' => $settings])->save();
    }, 'setup.charges_tax', true],
    'save dropping the ZATCA subtree' => [function (Company $c) {
        $c->forceFill(['settings' => ['setup' => ['charges_tax' => true]]])->save();
    }, 'setup.charges_tax', true],
]);

it('never lets a stale company erase a ZATCA identity written after it was loaded', function (Closure $write, string $path, mixed $expected) {
    $company = chainTestCompany();
    ZatcaCompanySettings::for($company)->merge(['branch_name' => 'Before']);
    app(ZatcaOnboarding::class)->disconnect($company->fresh());
    $stale = $company->fresh();

    // Another request onboards a device after $stale was loaded.
    ZatcaCompanySettings::for($company->fresh())->recordIssuedCredentials(ipIdentity(['environment' => 'simulation', 'secret' => 'new', 'secret_encrypted' => null]), ZatcaEnvironment::Simulation);
    $current = ZatcaCompanySettings::for($company->fresh())->all();

    $write($stale);

    $saved = $company->fresh()->settings;
    expect($saved['zatca'])->toBe($current)
        ->and($stale->settings['zatca'])->toBe($current);
    is_callable($expected)
        ? expect($expected(data_get($saved, $path)))->toBeTrue()
        : expect(data_get($saved, $path))->toBe($expected);
})->with('settings writers');

it('never lets a stale company bring back a retired identity', function (Closure $write, string $path, mixed $expected) {
    $company = chainTestCompany(environment: ZatcaEnvironment::Production, extra: ['production_request_id' => '9001']);
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $stale = $company->fresh();
    $retiredCsid = ZatcaCompanySettings::for($stale)->csid();

    app(ZatcaOnboarding::class)->retireProductionDevice($company->fresh(), $owner, '300000000000003', 'The EGS server was decommissioned for good.', 'password', null);
    $current = ZatcaCompanySettings::for($company->fresh())->all();

    $write($stale);

    $settings = ZatcaCompanySettings::for($company->fresh());
    expect($settings->all())->toBe($current)
        ->and($settings->csid())->toBeNull()
        ->and($settings->hasProtectedIdentity())->toBeFalse()
        ->and($settings->all()['retired_devices'][0]['csid'])->toBe($retiredCsid);
    is_callable($expected)
        ? expect($expected(data_get($company->fresh()->settings, $path)))->toBeTrue()
        : expect(data_get($company->fresh()->settings, $path))->toBe($expected);
})->with('settings writers');

it('refuses to reuse a retired identity through the settings API or the page', function () {
    $company = chainTestCompany(environment: ZatcaEnvironment::Production, extra: ['production_request_id' => '9001']);
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $retired = ZatcaCompanySettings::for($company)->all();

    app(ZatcaOnboarding::class)->retireProductionDevice($company->fresh(), $owner, '300000000000003', 'The EGS server was decommissioned for good.', 'password', null);
    $raw = ipRaw($company);

    expect(fn () => ZatcaCompanySettings::for($company->fresh())->merge(['csid' => $retired['csid']]))->toThrow(RuntimeException::class)
        ->and(fn () => ZatcaCompanySettings::for($company->fresh())->merge(['certificate' => str_replace("\n", "\r\n", $retired['certificate'])]))->toThrow(RuntimeException::class);

    $this->actingAs($owner);
    app()->instance('current_company', $company);
    Livewire::test('pages::settings.zatca', ['company' => $company->fresh()])
        ->set('manual_csid', $retired['csid'])
        ->set('manual_secret', 'test-secret')
        ->set('manual_certificate', $retired['certificate'])
        ->set('manual_private_key', chainTestKeys()['private_key'])
        ->call('saveManualCredentials')
        ->assertSet('lastError', fn ($error) => filled($error));

    expect(ipRaw($company))->toBe($raw);
});

it('keeps the ZATCA subtree when the dashboard dismisses the setup banner', function () {
    $company = chainTestCompany();
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);
    app()->instance('current_company', $company);
    $zatca = ZatcaCompanySettings::for($company)->all();

    Livewire::test('pages::dashboard.index', ['company' => $company])->call('dismissSetupBanner');

    expect($company->fresh()->settings['zatca'])->toBe($zatca)
        ->and(data_get($company->fresh()->settings, 'setup.migration_banner_dismissed'))->toBeTrue();
});

it('creates companies through the setup wizard action without any ZATCA subtree', function () {
    $company = app(CreateCompany::class)->handle(
        user: User::factory()->create(),
        name: 'Wizard Saudi Co',
        country: Country::SaudiArabia,
        attributes: ['settings' => ['setup' => ['charges_tax' => true]]],
    );

    expect($company->fresh()->settings)->not->toHaveKey('zatca')
        ->and(data_get($company->fresh()->settings, 'setup.charges_tax'))->toBeTrue();
});

it('writes unrelated settings exactly as before', function () {
    $company = chainTestCompany();
    $zatca = ZatcaCompanySettings::for($company)->all();

    $company->setOnboardingState(['enabled' => true]);
    $company->fresh()->setInboxState(['ocr_enabled' => true]);
    $company->fresh()->forceFill(['name' => 'Renamed Saudi'])->save();

    $settings = $company->fresh()->settings;
    expect($settings['onboarding']['enabled'])->toBeTrue()
        ->and($settings['inbox']['ocr_enabled'])->toBeTrue()
        ->and($settings['zatca'])->toBe($zatca)
        ->and($company->fresh()->name)->toBe('Renamed Saudi');
});

it('reads the stored ZATCA subtree under a row lock when a model save changes settings', function () {
    $company = chainTestCompany();

    DB::enableQueryLog();
    $company->setMcpState(['agentic_writes' => false]);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    $lock = $queries->search(fn ($sql) => str_contains($sql, 'from `companies`') && str_ends_with(trim($sql), 'for update'));
    $update = $queries->search(fn ($sql) => str_starts_with($sql, 'update `companies`'));
    expect($lock)->not->toBeFalse()
        ->and($update)->not->toBeFalse()
        ->and($lock)->toBeLessThan($update);
});

// 5. Restored copies

it('carries no identity into a restored copy and lets the copy onboard its own', function () {
    $original = ipIdentity(['environment' => 'production']);
    $transferred = ZatcaCompanySettings::forTransfer($original, 1);

    expect(ZatcaCompanySettings::protectsIdentity($transferred))->toBeFalse();

    $copy = ipStore(chainTestCompany(), $transferred);
    $settings = ZatcaCompanySettings::for($copy);
    expect($settings->hasProtectedIdentity())->toBeFalse()
        ->and($settings->requiresFreshOnboarding())->toBeTrue();

    // Its own onboarding can start and be reset...
    $settings->merge([
        'egs_serial' => 'EGS-COPY',
        'private_key' => chainTestKeys()['private_key'],
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nCOPY\n-----END CERTIFICATE REQUEST-----\n",
    ]);
    app(ZatcaOnboarding::class)->disconnect($copy->fresh());

    // ...but it can never take the original identity, and credentials entered
    // by hand are protected like anywhere else.
    expect(fn () => ZatcaCompanySettings::for($copy->fresh())->merge(['csid' => $original['csid']]))->toThrow(RuntimeException::class);

    ZatcaCompanySettings::for($copy->fresh())->merge([
        'csid' => base64_encode('copy-manual-csid'),
        'secret' => 'copy-secret',
        'certificate' => "-----BEGIN CERTIFICATE-----\nCOPY\n-----END CERTIFICATE-----\n",
        'private_key' => chainTestKeys()['private_key'],
        'manual_credentials' => true,
    ]);

    expect(ZatcaCompanySettings::for($copy->fresh())->hasProtectedIdentity())->toBeTrue()
        ->and(ZatcaCompanySettings::for($copy->fresh())->requiresFreshOnboarding())->toBeTrue();
});
