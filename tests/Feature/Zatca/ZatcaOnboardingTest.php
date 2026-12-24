<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Services\Zatca\TlvQrEncoder;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaInvoiceStamper;
use App\Services\Zatca\ZatcaOnboarding;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'SA',
        'currency_code' => 'SAR',
        'tax_number' => '399999999900003',
        'name' => 'Speed Tech',
        'legal_name' => 'Speed Tech LLC',
        'company_registration_number' => '1010010000',
        'timezone' => 'Asia/Riyadh',
        'address_street_name' => 'Prince Sultan',
        'address_building_number' => '2322',
        'address_district' => 'Al-Murabba',
        'address_city' => 'Riyadh',
        'address_postal_code' => '23333',
    ]);
    app()->instance('current_company', $this->company);

    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function zatcaFakeCertificateToken(): string
{
    $config = ['config' => zatcaTestOpensslConfig(), 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = openssl_pkey_new($config);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'EGS'], $key, $config), null, $key, 30, $config);
    openssl_x509_export($cert, $pem);
    $body = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem);

    return base64_encode($body);
}

/**
 * The shape the compliance endpoint answers with: REPORTED for simplified
 * samples, CLEARED for standard ones.
 */
function zatcaComplianceAnswer(string $xml, string $validation = 'PASS'): array
{
    $simplified = (bool) preg_match('/<cbc:InvoiceTypeCode[^>]*name="02/', $xml);

    return [
        'validationResults' => ['status' => $validation, 'infoMessages' => [], 'warningMessages' => [], 'errorMessages' => []],
        'reportingStatus' => $simplified ? 'REPORTED' : null,
        'clearanceStatus' => $simplified ? null : 'CLEARED',
    ];
}

function fakeFatoora(): void
{
    $token = zatcaFakeCertificateToken();

    Http::fake([
        '*/compliance/invoices' => fn ($request) => Http::response(zatcaComplianceAnswer((string) base64_decode($request->data()['invoice']))),
        '*/compliance' => Http::response(['requestID' => 1234, 'binarySecurityToken' => $token, 'secret' => 'compliance-secret']),
        '*/production/csids' => Http::response(['requestID' => 5678, 'binarySecurityToken' => $token, 'secret' => 'production-secret']),
    ]);
}

it('generates a CSR with the ZATCA template and EGS alternative names', function () {
    ZatcaCompanySettings::for($this->company)->merge(['environment' => 'simulation', 'invoice_types' => '0100']);

    app(ZatcaOnboarding::class)->createDevice($this->company);

    $csr = (string) ZatcaCompanySettings::for($this->company->fresh())->csrPem();
    $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $csr));

    expect($csr)->toStartWith('-----BEGIN CERTIFICATE REQUEST-----')
        ->and($der)->toContain('PREZATCA-Code-Signing')
        ->and($der)->toContain('399999999900003')
        ->and($der)->toContain('0100');

    $details = openssl_pkey_get_details(openssl_csr_get_public_key($csr));
    expect($details['ec']['curve_name'])->toBe('secp256k1');
});

it('lists the company fields ZATCA rejects', function () {
    $this->company->forceFill(['tax_number' => '123', 'address_postal_code' => '12'])->save();

    $issues = app(ZatcaOnboarding::class)->profileIssues($this->company->fresh());

    expect($issues)->toHaveKeys(['tax_number', 'address_postal_code'])
        ->not->toHaveKey('crn');
});

it('walks the wizard from company data to a live connection', function () {
    fakeFatoora();
    $this->actingAs($this->user);

    $component = Livewire::test('pages::settings.zatca', ['company' => $this->company])
        ->assertSee('data-test="zatca-step-profile"', false)
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->assertSee('data-test="zatca-step-device"', false)
        ->call('createDevice')
        ->assertSee('data-test="zatca-step-otp"', false)
        ->set('otp', '١٢٣٤٥٦')
        ->call('issueComplianceCsid')
        ->assertSee('data-test="zatca-step-checks"', false);

    $onboarding = app(ZatcaOnboarding::class);
    foreach ($onboarding->sampleKeys($this->company->fresh()) as $key) {
        expect($component->call('runCheck', $key)->effects['returns'][0]['status'] ?? null)->toBe('passed');
    }

    $component->call('activate')
        ->assertSee('data-test="zatca-csid-ready"', false);

    $settings = ZatcaCompanySettings::for($this->company->fresh());
    expect($settings->isReadyForReporting())->toBeTrue()
        ->and($settings->secret())->toBe('production-secret')
        ->and($settings->certificatePem())->toStartWith('-----BEGIN CERTIFICATE-----')
        ->and($onboarding->currentStep($this->company->fresh()))->toBe(ZatcaOnboarding::STEP_DONE);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/compliance') && ($request->header('OTP')[0] ?? null) === '123456');
    Http::assertSentCount(1 + 6 + 1);
});

it('shows a friendly message when ZATCA rejects the OTP', function () {
    Http::fake(['*/compliance' => Http::response(['errorCode' => 'Invalid-OTP', 'errorMessage' => 'The provided OTP is invalid'], 400)]);
    ZatcaCompanySettings::for($this->company)->merge(['profile_confirmed' => true]);
    app(ZatcaOnboarding::class)->createDevice($this->company);
    $this->actingAs($this->user);

    Livewire::test('pages::settings.zatca', ['company' => $this->company->fresh()])
        ->set('otp', '000000')
        ->call('issueComplianceCsid')
        ->assertSet('lastError', __('The verification code is wrong or expired. Create a new code in the Fatoora portal and try again.'))
        ->assertSee('data-test="zatca-step-otp"', false);
});

it('adds the certificate public key and signature to simplified QR codes', function () {
    $token = zatcaFakeCertificateToken();
    $certificate = ZatcaCompanySettings::certificatePemFromToken($token);
    $stamper = app(ZatcaInvoiceStamper::class);

    expect($stamper->publicKeyDer($certificate))->not->toBeNull()
        ->and($stamper->certificateSignature($certificate))->not->toBeNull();

    $qr = app(TlvQrEncoder::class)->encode([
        'seller_name' => 'Speed Tech LLC',
        'vat_number' => '399999999900003',
        'timestamp' => '2026-12-22T10:00:00',
        'invoice_total' => '115.00',
        'vat_total' => '15.00',
        'public_key' => $stamper->publicKeyDer($certificate),
        'certificate_signature' => $stamper->certificateSignature($certificate),
    ]);

    expect(app(TlvQrEncoder::class)->decode($qr))->toHaveKeys([8, 9]);
});
