<?php

use App\Enums\CompanyRole;
use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Zatca\ZatcaChainLedger;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaOnboarding;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| A device identity is only changed or removed once nothing depends on it,
| decided under the company row lock that every identity write takes. And
| onboarding never contacts ZATCA for a company whose identity is protected.
*/

function rsRaw(Company $company): string
{
    return (string) DB::table('companies')->where('id', $company->id)->value('settings');
}

/**
 * @param  array<string, mixed>  $zatca
 */
function rsStore(Company $company, array $zatca): Company
{
    $settings = (array) (json_decode(rsRaw($company), true) ?? []);
    $settings['zatca'] = $zatca;
    DB::table('companies')->where('id', $company->id)->update(['settings' => json_encode($settings)]);

    return $company->fresh();
}

function rsOwner(Company $company): User
{
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    return $owner;
}

function rsOnPage(Company $company)
{
    app()->instance('current_company', $company);

    return Livewire::actingAs(rsOwner($company))->test('pages::settings.zatca', ['company' => $company]);
}

/**
 * Compliance credentials and a CSR left from an earlier onboarding, so
 * both CSID requests would otherwise go ahead.
 *
 * @return array<string, mixed>
 */
function rsOnboardingLeftovers(): array
{
    return [
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nLEFTOVER\n-----END CERTIFICATE REQUEST-----\n",
        'compliance_csid' => base64_encode('compliance-token'),
        'compliance_secret_encrypted' => Crypt::encryptString('compliance-secret'),
        'compliance_request_id' => '555',
        'compliance_checks' => [],
    ];
}

function rsCertificateToken(): string
{
    return base64_encode((string) preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', chainTestKeys()['certificate']));
}

beforeEach(function () {
    Storage::fake(config('zatca.xml_disk'));
    config(['zatca.enabled' => true]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

dataset('in-flight statuses', [
    ZatcaSubmissionStatus::Pending, ZatcaSubmissionStatus::Queued, ZatcaSubmissionStatus::Processing,
    ZatcaSubmissionStatus::Submitted, ZatcaSubmissionStatus::Failed, ZatcaSubmissionStatus::SubmissionUnknown,
]);

dataset('identity resets', [
    'disconnect' => [fn (Company $c) => app(ZatcaOnboarding::class)->disconnect($c)],
    'createDevice' => [fn (Company $c) => app(ZatcaOnboarding::class)->createDevice($c)],
    'new EGS serial' => [fn (Company $c) => ZatcaCompanySettings::for($c)->merge(['egs_serial' => 'EGS-2'])],
    'drop the device key' => [fn (Company $c) => ZatcaCompanySettings::for($c)->merge(['csr' => null, 'private_key_encrypted' => null])],
    'replace the credentials' => [fn (Company $c) => ZatcaCompanySettings::for($c)->merge(['csid' => base64_encode('other-csid'), 'secret' => 'other-secret'])],
]);

// 1. Simulation identity resets and outstanding documents

it('refuses to change a Simulation identity while any document is on its way to ZATCA', function (ZatcaSubmissionStatus $status, Closure $reset) {
    $company = chainTestCompany();
    expect(ZatcaCompanySettings::for($company)->hasProtectedIdentity())->toBeFalse();
    chainTestInvoice($company, 'RS-FLIGHT')->forceFill(['zatca_status' => $status])->save();
    $raw = rsRaw($company);

    expect(fn () => $reset($company))->toThrow(RuntimeException::class, 'still being submitted');

    expect(rsRaw($company))->toBe($raw);
    Http::assertNothingSent();
})->with('in-flight statuses')->with('identity resets');

it('refuses to change a Simulation identity while a document signed by it needs attention', function (Closure $reset) {
    $company = chainTestCompany();
    $chain = app(ZatcaChainLedger::class)->active($company, ZatcaCompanySettings::for($company));
    chainTestInvoice($company, 'RS-RMI')->forceFill([
        'zatca_status' => ZatcaSubmissionStatus::RequiresManualIntervention,
        'zatca_chain_id' => $chain->id,
        'zatca_icv' => 1,
    ])->save();
    $raw = rsRaw($company);

    expect(fn () => $reset($company))->toThrow(RuntimeException::class, 'need attention');
    expect(rsRaw($company))->toBe($raw);
})->with('identity resets');

it('resets a Simulation identity once nothing depends on it', function () {
    $company = chainTestCompany();
    foreach ([
        ZatcaSubmissionStatus::Reported, ZatcaSubmissionStatus::Cleared, ZatcaSubmissionStatus::Rejected,
        ZatcaSubmissionStatus::LocalOnly, ZatcaSubmissionStatus::Skipped,
    ] as $i => $status) {
        chainTestInvoice($company, 'RS-DONE-'.$i)->forceFill(['zatca_status' => $status])->save();
    }
    // Not signed by the device: resubmitted on the next one.
    chainTestInvoice($company, 'RS-UNCHAINED')->forceFill(['zatca_status' => ZatcaSubmissionStatus::RequiresManualIntervention])->save();

    app(ZatcaOnboarding::class)->disconnect($company);
    ZatcaCompanySettings::for($company->fresh())->merge(['environment' => 'production']);

    $after = ZatcaCompanySettings::for($company->fresh());
    expect($after->hasProductionCredentials())->toBeFalse()
        ->and($after->deviceIdentity())->toBeNull()
        ->and($after->environment())->toBe(ZatcaEnvironment::Production)
        ->and($after->all()['credentials_environment'])->toBeNull();
});

it('decides from the documents as locked, never from what a stale company object saw', function () {
    $company = chainTestCompany();
    $stale = $company->fresh();
    chainTestInvoice($company, 'RS-LATE')->forceFill(['zatca_status' => ZatcaSubmissionStatus::Submitted])->save();
    $raw = rsRaw($company);

    expect(fn () => app(ZatcaOnboarding::class)->disconnect($stale))->toThrow(RuntimeException::class, 'still being submitted')
        ->and(fn () => ZatcaCompanySettings::for($stale)->merge(['egs_serial' => null]))->toThrow(RuntimeException::class, 'still being submitted');
    expect(rsRaw($company))->toBe($raw);
});

it('checks the documents inside the identity write, after locking the company and then the chain', function () {
    $company = chainTestCompany();
    app(ZatcaChainLedger::class)->active($company, ZatcaCompanySettings::for($company));

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(ZatcaOnboarding::class)->disconnect($company);
    DB::disableQueryLog();
    $queries = array_values(array_map(fn ($entry) => (string) $entry['query'], DB::getQueryLog()));

    $index = fn (Closure $match) => array_key_first(array_filter($queries, $match));
    $companyLock = $index(fn ($sql) => str_contains($sql, 'from `companies`') && str_ends_with(trim($sql), 'for update'));
    $chainLock = $index(fn ($sql) => str_contains($sql, 'from `zatca_chains`') && str_ends_with(trim($sql), 'for update'));
    $documents = $index(fn ($sql) => str_contains($sql, 'from `invoices`') && str_contains($sql, '`zatca_status`'));
    $write = $index(fn ($sql) => str_starts_with($sql, 'update `companies`'));

    expect($companyLock)->not->toBeNull()
        ->and($chainLock)->toBeGreaterThan($companyLock)
        ->and($documents)->toBeGreaterThan($chainLock)
        ->and($write)->toBeGreaterThan($documents);
});

it('leaves onboarding drafts and settings that are not the identity alone', function () {
    $company = chainTestCompany();
    chainTestInvoice($company, 'RS-BUSY')->forceFill(['zatca_status' => ZatcaSubmissionStatus::Submitted])->save();

    ZatcaCompanySettings::for($company)->merge(['enabled' => false, 'branch_name' => 'Jeddah', 'compliance_checks' => []]);
    expect(ZatcaCompanySettings::for($company->fresh())->all())->toMatchArray(['enabled' => false, 'branch_name' => 'Jeddah']);

    // No complete identity, so nothing can have been signed with it.
    $draft = rsStore(chainTestCompany('300000000000013', 'EGS-DRAFT'), [
        'environment' => 'simulation',
        'egs_serial' => 'EGS-DRAFT',
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nDRAFT\n-----END CERTIFICATE REQUEST-----\n",
        'private_key_encrypted' => Crypt::encryptString(chainTestKeys()['private_key']),
    ]);
    chainTestInvoice($draft, 'RS-DRAFT')->forceFill(['zatca_status' => ZatcaSubmissionStatus::Queued])->save();

    app(ZatcaOnboarding::class)->disconnect($draft);
    expect(ZatcaCompanySettings::for($draft->fresh())->csrPem())->toBeNull();
});

// 2. The settings page goes through the same check

it('refuses every page action that would change a Simulation identity while a document is in flight', function () {
    $company = chainTestCompany();
    $company->forceFill([
        'company_registration_number' => '1010010000',
        'address_street_name' => 'Prince Sultan',
        'address_building_number' => '2322',
        'address_district' => 'Al-Murabba',
        'address_city' => 'Riyadh',
        'address_postal_code' => '23333',
    ])->save();
    // Onboarding keeps the CSR, which is what marks the device as issued for the invoice types.
    ZatcaCompanySettings::for($company)->merge(['csr' => "-----BEGIN CERTIFICATE REQUEST-----\nSIM\n-----END CERTIFICATE REQUEST-----\n"]);
    $company = $company->fresh();
    expect(ZatcaCompanySettings::for($company)->hasProtectedIdentity())->toBeFalse();
    chainTestInvoice($company, 'RS-PAGE')->forceFill(['zatca_status' => ZatcaSubmissionStatus::Submitted])->save();
    $raw = rsRaw($company);
    $identity = ZatcaCompanySettings::for($company)->deviceIdentity();

    $page = rsOnPage($company);
    $page->call('startOver')->assertSet('lastError', fn ($error) => str_contains((string) $error, 'still being submitted'));
    $page->call('startOver', 'production')->assertSet('lastError', fn ($error) => str_contains((string) $error, 'still being submitted'));
    $page->call('backToDevice')->assertSet('lastError', fn ($error) => str_contains((string) $error, 'still being submitted'));
    $page->set('environment', 'simulation')->call('createDevice')
        ->assertSet('lastErrorDetails', fn ($details) => str_contains((string) $details, 'still being submitted'));
    $page->set('manual_csid', base64_encode('manual-csid'))->set('manual_secret', 'manual-secret')
        ->set('manual_certificate', chainTestKeys()['certificate'])->set('manual_private_key', chainTestKeys()['private_key'])
        ->call('saveManualCredentials')->assertSet('lastError', fn ($error) => str_contains((string) $error, 'still being submitted'));
    expect(rsRaw($company))->toBe($raw);

    // Changing the invoice types needs a new device: refused, and the old types are kept.
    $page->set('invoice_types', '1000')->call('saveProfile')->assertHasErrors('invoice_types');
    $after = ZatcaCompanySettings::for($company->fresh());
    expect($after->invoiceTypes())->toBe('1100')
        ->and($after->deviceIdentity())->toBe($identity);

    Http::assertNothingSent();
});

it('lets the page start over once nothing depends on the Simulation identity', function () {
    $company = chainTestCompany();
    chainTestInvoice($company, 'RS-REPORTED')->forceFill(['zatca_status' => ZatcaSubmissionStatus::Reported])->save();

    rsOnPage($company)->call('startOver', 'simulation')->assertSet('lastError', null);

    expect(ZatcaCompanySettings::for($company->fresh())->deviceIdentity())->toBeNull();
});

// 3. No ZATCA request for a protected identity

dataset('protected identities', [
    'stamped Production' => [fn () => chainTestCompany('300000000000003', 'EGS-PROD', ZatcaEnvironment::Production, ['production_request_id' => '9001'])],
    'unstamped Simulation' => [fn () => rsStore(chainTestCompany(), [
        'environment' => 'simulation', 'egs_serial' => 'EGS-OLD', 'csid' => base64_encode('old-csid'),
        'secret_encrypted' => Crypt::encryptString('old-secret'), 'certificate' => chainTestKeys()['certificate'],
        'private_key_encrypted' => Crypt::encryptString(chainTestKeys()['private_key']), 'production_request_id' => '7001',
    ])],
    'manual credentials' => [fn () => rsStore(chainTestCompany(), [
        'environment' => 'simulation', 'csid' => base64_encode('manual-csid'), 'secret_encrypted' => Crypt::encryptString('manual-secret'),
        'certificate' => chainTestKeys()['certificate'], 'private_key_encrypted' => Crypt::encryptString(chainTestKeys()['private_key']),
        'manual_credentials' => true,
    ])],
    'partial: request id only' => [fn () => rsStore(chainTestCompany(), ['environment' => 'production', 'production_request_id' => '7001'])],
]);

it('never asks ZATCA for a compliance CSID while the identity is protected', function (Closure $make) {
    $company = $make();
    $company = rsStore($company, ZatcaCompanySettings::for($company)->all() + rsOnboardingLeftovers());
    expect(ZatcaCompanySettings::for($company)->hasProtectedIdentity())->toBeTrue();
    Http::fake();
    $raw = rsRaw($company);

    expect(fn () => app(ZatcaOnboarding::class)->issueComplianceCsid($company, '123456'))->toThrow(RuntimeException::class, 'retire the Production device first');

    Http::assertNothingSent();
    expect(rsRaw($company))->toBe($raw);
})->with('protected identities');

it('never asks ZATCA for a production CSID while the identity is protected', function (Closure $make) {
    $company = $make();
    $company = rsStore($company, ZatcaCompanySettings::for($company)->all() + rsOnboardingLeftovers());
    Http::fake();
    $raw = rsRaw($company);

    expect(fn () => app(ZatcaOnboarding::class)->issueProductionCsid($company))->toThrow(RuntimeException::class, 'retire the Production device first');

    Http::assertNothingSent();
    expect(rsRaw($company))->toBe($raw);
})->with('protected identities');

it('re-reads the identity instead of trusting a stale company before contacting ZATCA', function () {
    $company = rsStore(chainTestCompany(), ['environment' => 'simulation', 'seller_name' => 'MEZAN Saudi LLC'] + rsOnboardingLeftovers());
    $stale = $company->fresh();
    expect(ZatcaCompanySettings::for($stale)->hasProtectedIdentity())->toBeFalse();

    rsStore($company, ZatcaCompanySettings::for($company)->all() + ['csid' => base64_encode('appeared-csid'), 'production_request_id' => '7002']);
    Http::fake();

    expect(fn () => app(ZatcaOnboarding::class)->issueComplianceCsid($stale, '123456'))->toThrow(RuntimeException::class)
        ->and(fn () => app(ZatcaOnboarding::class)->issueProductionCsid($company->fresh()))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('refuses the page OTP step without contacting ZATCA for a protected identity', function () {
    $company = chainTestCompany('300000000000003', 'EGS-PROD', ZatcaEnvironment::Production, ['production_request_id' => '9001']);
    $company = rsStore($company, ZatcaCompanySettings::for($company)->all() + rsOnboardingLeftovers());
    Http::fake();
    $raw = rsRaw($company);

    rsOnPage($company)->set('otp', '123456')->call('issueComplianceCsid')->assertSet('lastError', fn ($error) => filled($error));

    Http::assertNothingSent();
    expect(rsRaw($company))->toBe($raw);
});

// 4. A fresh Simulation company still onboards, and its reset follows the same rules

it('onboards a fresh company in Simulation, stamps it, and resets it only once nothing is in flight', function () {
    $company = Company::factory()->create([
        'address_country' => 'SA', 'currency_code' => 'SAR', 'tax_number' => '300000000000003',
        'name' => 'MEZAN Saudi', 'legal_name' => 'MEZAN Saudi LLC', 'timezone' => 'Asia/Riyadh',
    ]);
    $onboarding = app(ZatcaOnboarding::class);
    ZatcaCompanySettings::for($company)->merge(['environment' => 'simulation', 'seller_name' => 'MEZAN Saudi LLC', 'profile_confirmed' => true]);

    $onboarding->createDevice($company->fresh());
    expect(ZatcaCompanySettings::for($company->fresh())->csrPem())->toStartWith('-----BEGIN CERTIFICATE REQUEST-----');

    // The device key has to match the certificate ZATCA returns.
    ZatcaCompanySettings::for($company->fresh())->merge(['private_key' => chainTestKeys()['private_key']]);

    Http::fake([
        '*/compliance' => Http::response(['requestID' => 555, 'binarySecurityToken' => base64_encode('compliance-token'), 'secret' => 'compliance-secret']),
        '*/production/csids' => Http::response(['requestID' => 556, 'binarySecurityToken' => rsCertificateToken(), 'secret' => 'simulation-production-secret']),
    ]);

    $onboarding->issueComplianceCsid($company->fresh(), '123456');
    $onboarding->issueProductionCsid($company->fresh());

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://gw-fatoora.zatca.gov.sa/e-invoicing/simulation/'));

    $settings = ZatcaCompanySettings::for($company->fresh());
    expect($settings->all()['credentials_environment'])->toBe('simulation')
        ->and($settings->hasProtectedIdentity())->toBeFalse()
        ->and($settings->isReadyForReporting())->toBeTrue()
        ->and($settings->deviceIdentity())->not->toBeNull();

    $invoice = chainTestInvoice($company->fresh(), 'RS-FRESH');
    expect(fn () => $onboarding->disconnect($company->fresh()))->toThrow(RuntimeException::class, 'still being submitted');

    Invoice::query()->withoutGlobalScopes()->whereKey($invoice->id)->update(['zatca_status' => ZatcaSubmissionStatus::Reported->value]);
    $onboarding->disconnect($company->fresh());

    expect(ZatcaCompanySettings::for($company->fresh())->deviceIdentity())->toBeNull();
    Http::assertSentCount(2);
});
