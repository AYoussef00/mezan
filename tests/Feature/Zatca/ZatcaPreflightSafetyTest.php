<?php

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\User;
use App\Services\Zatca\FatooraClient;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaEnvironmentBlocked;
use App\Services\Zatca\ZatcaOnboarding;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Preflight safety before the first supervised Simulation run: a live
| Production device is never silently replaced, requests only go to the
| official gateway of an allowed environment, and a compliance sample only
| passes on an explicit success answer.
*/

function pfLiveProduction(): Company
{
    return chainTestCompany(environment: ZatcaEnvironment::Production, extra: ['production_request_id' => '9001']);
}

function pfOwner(Company $company, CompanyRole $role = CompanyRole::Owner): User
{
    $user = User::factory()->create();
    $company->members()->attach($user, ['role' => $role->value]);

    return $user;
}

beforeEach(function () {
    Storage::fake(config('zatca.xml_disk'));
    config(['zatca.enabled' => true]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// 1. A live Production device is protected

it('refuses every reset and device action on a live Production company and leaves it untouched', function () {
    $company = pfLiveProduction();
    $before = $company->settings;
    $onboarding = app(ZatcaOnboarding::class);
    $settings = ZatcaCompanySettings::for($company);

    expect($settings->hasProtectedIdentity())->toBeTrue();
    expect(fn () => $onboarding->createDevice($company))->toThrow(RuntimeException::class);
    expect(fn () => $onboarding->disconnect($company))->toThrow(RuntimeException::class);

    foreach ([
        ['csr' => null, 'private_key_encrypted' => null],
        ['environment' => 'simulation'],
        ['egs_serial' => null],
        ['csid' => 'other'],
        ['certificate' => null],
        ['secret' => 'other-secret'],
        ['private_key' => 'other-key'],
        ['production_request_id' => null],
    ] as $state) {
        expect(fn () => $settings->merge($state))->toThrow(RuntimeException::class);
    }

    expect($company->fresh()->settings)->toBe($before);

    // Settings that are not the device identity still save.
    $settings->merge(['enabled' => false, 'branch_name' => 'HQ']);
    expect(ZatcaCompanySettings::for($company->fresh())->hasProtectedIdentity())->toBeTrue();
});

it('shows an error instead of wiping a live Production device from the settings page', function () {
    $company = pfLiveProduction();
    $before = ZatcaCompanySettings::for($company)->all();
    $this->actingAs(pfOwner($company));
    app()->instance('current_company', $company);

    $page = Livewire::test('pages::settings.zatca', ['company' => $company]);

    $page->call('startOver')->assertSet('lastError', fn ($error) => filled($error));
    $page->call('startOver', 'simulation')->assertSet('lastError', fn ($error) => filled($error));
    $page->call('backToDevice')->assertSet('lastError', fn ($error) => filled($error));
    $page->set('environment', 'simulation')->call('createDevice')->assertSet('lastError', fn ($error) => filled($error));
    $page->set('manual_csid', 'x')->set('manual_secret', 'y')->set('manual_certificate', 'z')->set('manual_private_key', 'k')
        ->call('saveManualCredentials')->assertSet('lastError', fn ($error) => filled($error));

    expect(ZatcaCompanySettings::for($company->fresh())->all())->toBe($before);
});

it('refuses to change invoice types under a live Production device', function () {
    $company = pfLiveProduction();
    $company->forceFill([
        'company_registration_number' => '1010010000', 'address_street_name' => 'Prince Sultan', 'address_building_number' => '2322',
        'address_district' => 'Al-Murabba', 'address_city' => 'Riyadh', 'address_postal_code' => '23333',
    ])->save();
    ZatcaCompanySettings::for($company)->merge(['crn' => '1010010000', 'invoice_types' => '1100']);
    $before = ZatcaCompanySettings::for($company->fresh())->all();
    $this->actingAs(pfOwner($company));

    Livewire::test('pages::settings.zatca', ['company' => $company->fresh()])
        ->set('invoice_types', '0100')
        ->call('saveProfile')
        ->assertHasErrors(['invoice_types']);

    expect(ZatcaCompanySettings::for($company->fresh())->all())->toBe($before);
});

it('retires a Production device only through the explicit owner workflow, keeping it on record', function () {
    $company = pfLiveProduction();
    $owner = pfOwner($company);
    $admin = pfOwner($company, CompanyRole::Admin);
    $onboarding = app(ZatcaOnboarding::class);
    $reason = 'The device server was replaced and needs a new EGS unit.';
    $before = ZatcaCompanySettings::for($company)->all();

    expect(fn () => $onboarding->retireProductionDevice($company, $admin, '300000000000003', $reason, 'password', null))->toThrow(AuthorizationException::class);
    expect(fn () => $onboarding->retireProductionDevice($company, $owner, '300000000000004', $reason, 'password', null))->toThrow(RuntimeException::class);
    expect(fn () => $onboarding->retireProductionDevice($company, $owner, '300000000000003', 'too short', 'password', null))->toThrow(RuntimeException::class);

    $pending = chainTestInvoice($company, 'PF-INFLIGHT');
    expect(fn () => $onboarding->retireProductionDevice($company, $owner, '300000000000003', $reason, 'password', null))->toThrow(RuntimeException::class);
    expect(ZatcaCompanySettings::for($company->fresh())->all())->toBe($before);

    $pending->forceFill(['zatca_status' => ZatcaSubmissionStatus::Reported])->save();
    $onboarding->retireProductionDevice($company->fresh(), $owner, '300 000 000 000 003', $reason, 'password', null);

    $after = ZatcaCompanySettings::for($company->fresh());
    $retired = $after->all()['retired_devices'][0];
    expect($after->hasProtectedIdentity())->toBeFalse()
        ->and($after->hasProductionCredentials())->toBeFalse()
        ->and($after->enabled())->toBeFalse()
        ->and($retired['csid'])->toBe($before['csid'])
        ->and($retired['secret_encrypted'])->toBe($before['secret_encrypted'])
        ->and($retired['private_key_encrypted'])->toBe($before['private_key_encrypted'])
        ->and($retired['egs_serial'])->toBe('EGS-1')
        ->and($retired['retired_by'])->toBe($owner->id)
        ->and($retired['reason'])->toBe($reason);

    $log = AccountingAuditLog::query()->withoutGlobalScopes()->where('company_id', $company->id)
        ->where('action', AuditAction::ZatcaProductionDeviceRetired->value)->sole();
    $payload = json_encode($log->payload);
    expect($log->payload['egs_serial_sha256'])->toBe(ZatcaCompanySettings::identityFingerprints($before)['egs_serial'])
        ->and(str_contains($payload, $before['secret_encrypted']))->toBeFalse()
        ->and(str_contains($payload, $before['csid']))->toBeFalse()
        ->and(str_contains($payload, 'EGS-1'))->toBeFalse();

    // A new device may now be prepared.
    $after->merge(['egs_serial' => 'EGS-2']);
    expect(ZatcaCompanySettings::for($company->fresh())->egSSerialNumber())->toBe('EGS-2');
});

it('still lets a Simulation company start over', function () {
    $company = chainTestCompany();

    app(ZatcaOnboarding::class)->disconnect($company);

    expect(ZatcaCompanySettings::for($company->fresh())->hasProductionCredentials())->toBeFalse();
});

// 2. Environment isolation

it('blocks Production requests outside a production application, before anything is sent', function () {
    Http::fake();

    expect(fn () => new FatooraClient(ZatcaEnvironment::Production))->toThrow(ZatcaEnvironmentBlocked::class);

    $company = pfLiveProduction();
    $invoice = zatca()->processPostedInvoice(chainTestInvoice($company, 'PF-PROD'));

    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($invoice->zatca_error_class)->toBe(ZatcaErrorClass::EnvironmentBlocked);
    Http::assertNothingSent();
});

it('allows the Production client only when the application runs in production', function () {
    $original = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(new FatooraClient(ZatcaEnvironment::Production))->toBeInstanceOf(FatooraClient::class);
    } finally {
        app()->detectEnvironment(fn () => $original);
    }

    expect(app()->environment())->toBe($original);
});

it('refuses a Simulation base URL that is not the official Simulation gateway', function (string $url) {
    Http::fake();
    config(['zatca.environments.simulation.base_url' => $url]);

    expect(fn () => new FatooraClient(ZatcaEnvironment::Simulation))->toThrow(ZatcaEnvironmentBlocked::class);

    $company = chainTestCompany();
    ZatcaCompanySettings::for($company)->merge(['csr' => "-----BEGIN CERTIFICATE REQUEST-----\nMIIB\n-----END CERTIFICATE REQUEST-----\n"]);
    expect(fn () => app(ZatcaOnboarding::class)->issueComplianceCsid($company->fresh(), '123456'))->toThrow(ZatcaEnvironmentBlocked::class);

    Http::assertNothingSent();
})->with([
    'production gateway' => 'https://gw-fatoora.zatca.gov.sa/e-invoicing/core',
    'developer portal' => 'https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal',
    'other host' => 'https://gw-fatoora.example.com/e-invoicing/simulation',
    'plain http' => 'http://gw-fatoora.zatca.gov.sa/e-invoicing/simulation',
    'look-alike host' => 'https://gw-fatoora.zatca.gov.sa.evil.test/e-invoicing/simulation',
    'empty' => '',
]);

it('accepts the official Simulation gateway, with or without a trailing slash', function () {
    config(['zatca.environments.simulation.base_url' => FatooraClient::OFFICIAL_BASE_URLS['simulation'].'/']);

    expect(new FatooraClient(ZatcaEnvironment::Simulation))->toBeInstanceOf(FatooraClient::class);
});

// 3. Strict compliance checks

it('passes a compliance sample only on an explicit success answer', function (bool $simplified, int $http, mixed $body, bool $passes, ?string $reason) {
    Http::fake(['*/compliance/invoices' => Http::response($body, $http, $http === 303 ? ['Location' => 'https://gw-fatoora.zatca.gov.sa/elsewhere'] : [])]);

    $result = (new FatooraClient(ZatcaEnvironment::Simulation))
        ->checkComplianceInvoice('compliance-csid', 'compliance-secret', 'hash', 'uuid', base64_encode('<Invoice/>'), $simplified);

    expect($result['passed'])->toBe($passes)
        ->and($result['reason'])->toBe($reason)
        ->and(json_encode($result))->not->toContain('compliance-secret');
    Http::assertSentCount(1);
})->with([
    'simplified reported' => [true, 200, ['validationResults' => ['status' => 'PASS', 'errorMessages' => [], 'warningMessages' => []], 'reportingStatus' => 'REPORTED'], true, null],
    'standard cleared with warnings' => [false, 202, ['validationResults' => ['status' => 'WARNING', 'errorMessages' => [], 'warningMessages' => [['code' => 'W1', 'message' => 'w']]], 'clearanceStatus' => 'CLEARED'], true, null],
    'empty 2xx' => [true, 200, '', false, 'unparseable_response'],
    'malformed body' => [true, 200, 'not json', false, 'unparseable_response'],
    'no validation status' => [true, 200, ['reportingStatus' => 'REPORTED'], false, 'missing_validation_status'],
    'no document status' => [true, 200, ['validationResults' => ['status' => 'PASS']], false, 'missing_reportingStatus'],
    'standard answered as reported' => [false, 200, ['validationResults' => ['status' => 'PASS'], 'reportingStatus' => 'REPORTED'], false, 'missing_clearanceStatus'],
    'not reported' => [true, 200, ['validationResults' => ['status' => 'PASS'], 'reportingStatus' => 'NOT_REPORTED'], false, 'reportingStatus_not_reported'],
    'validation error' => [true, 200, ['validationResults' => ['status' => 'ERROR'], 'reportingStatus' => 'REPORTED'], false, 'validation_status_error'],
    'unknown validation status' => [true, 200, ['validationResults' => ['status' => 'MAYBE'], 'reportingStatus' => 'REPORTED'], false, 'validation_status_maybe'],
    'errors returned' => [true, 200, ['validationResults' => ['status' => 'PASS', 'errorMessages' => [['code' => 'E1', 'message' => 'bad']]], 'reportingStatus' => 'REPORTED'], false, 'errors_returned'],
    'redirect not followed' => [true, 303, ['message' => 'see other'], false, 'http_303'],
    'bad request' => [true, 400, ['validationResults' => ['status' => 'ERROR', 'errorMessages' => [['code' => 'E', 'message' => 'x']]]], false, 'http_400'],
    'server error' => [true, 500, '', false, 'http_500'],
]);

it('sends compliance samples strictly, without redirects or a Clearance-Status header', function () {
    $seen = [];
    Http::fake(function ($request, array $options) use (&$seen) {
        $seen[] = ['allow_redirects' => $options['allow_redirects'] ?? 'default', 'clearance' => $request->hasHeader('Clearance-Status')];

        return Http::response(['validationResults' => ['status' => 'PASS'], 'reportingStatus' => 'REPORTED']);
    });

    (new FatooraClient(ZatcaEnvironment::Simulation))->checkComplianceInvoice('c', 's', 'h', 'u', base64_encode('<Invoice/>'), true);

    expect($seen)->toBe([['allow_redirects' => false, 'clearance' => false]]);
});

it('records a failed compliance check with diagnostics and no secrets', function () {
    $company = chainTestCompany();
    ZatcaCompanySettings::for($company)->merge([
        'compliance_csid' => base64_encode('compliance-csid-value'),
        'compliance_secret' => 'compliance-secret-value',
        'compliance_certificate' => chainTestKeys()['certificate'],
        'compliance_request_id' => '77',
    ]);
    Http::fake(['*/compliance/invoices' => Http::response(['validationResults' => ['status' => 'PASS']])]);

    $result = app(ZatcaOnboarding::class)->runComplianceCheck($company->fresh(), 'simplified_invoice');

    $stored = ZatcaCompanySettings::for($company->fresh())->complianceChecks()['simplified_invoice'];
    expect($result['status'])->toBe('failed')
        ->and($stored['status'])->toBe('failed')
        ->and($stored['diagnostics'])->toBe(['reason' => 'missing_reportingStatus', 'http_status' => 200, 'validation_status' => 'PASS', 'document_status' => null])
        ->and(json_encode($stored))->not->toContain('compliance-secret-value')
        ->and(app(ZatcaOnboarding::class)->checksPassed($company->fresh()))->toBeFalse();
});

// 4. No real requests from ZATCA tests

it('runs every ZATCA test with stray HTTP requests prevented', function () {
    expect(Http::preventingStrayRequests())->toBeTrue();
});
