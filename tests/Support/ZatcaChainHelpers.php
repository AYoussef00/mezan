<?php

use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\ZatcaChain;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaSubmissionService;

function chainTestKeys(): array
{
    static $keys = null;
    if ($keys !== null) {
        return $keys;
    }

    $config = ['config' => zatcaTestOpensslConfig(), 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = openssl_pkey_new($config);
    $csr = openssl_csr_new(['commonName' => 'MEZAN-CHAIN-TEST', 'organizationName' => 'MEZAN', 'countryName' => 'SA'], $key, $config);
    $cert = openssl_csr_sign($csr, null, $key, 365, $config);
    openssl_pkey_export($key, $privatePem, null, $config);
    openssl_x509_export($cert, $certPem);

    return $keys = ['private_key' => $privatePem, 'certificate' => $certPem];
}

/**
 * A Saudi company whose device credentials were stored the way onboarding
 * stores them once ZATCA issues them, stamped with $environment. Simulation
 * companies can be reset freely; Production ones are protected.
 */
function chainTestCompany(string $vat = '300000000000003', string $egs = 'EGS-1', ZatcaEnvironment $environment = ZatcaEnvironment::Simulation, array $extra = []): Company
{
    $company = Company::factory()->create([
        'address_country' => 'SA',
        'currency_code' => 'SAR',
        'tax_number' => $vat,
        'name' => 'MEZAN Saudi',
        'legal_name' => 'MEZAN Saudi LLC',
        'timezone' => 'Asia/Riyadh',
    ]);

    ZatcaCompanySettings::for($company)->recordIssuedCredentials([
        'enabled' => true,
        'seller_name' => 'MEZAN Saudi LLC',
        'environment' => $environment->value,
        'egs_serial' => $egs,
        'csid' => base64_encode('test-csid'),
        'secret' => 'test-secret',
    ] + $extra + chainTestKeys(), $environment);

    return $company->fresh();
}

function chainTestInvoice(Company $company, string $number, ?string $buyerVat = null): Invoice
{
    app()->instance('current_company', $company);

    $contact = Contact::create(array_filter([
        'display_name' => 'Customer '.$number,
        'is_customer' => true,
        'tax_number' => $buyerVat,
        'billing_line1' => $buyerVat ? 'King Fahd Rd' : null,
        'billing_city' => $buyerVat ? 'Riyadh' : null,
        'billing_postal_code' => $buyerVat ? '12345' : null,
    ]));

    $invoice = Invoice::create([
        'contact_id' => $contact->id,
        'invoice_no' => $number,
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'SAR',
        'subtotal_cents' => 10000,
        'tax_cents' => 1500,
        'total_cents' => 11500,
    ]);
    $invoice->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->value('id'),
        'description' => 'Service',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 1500,
        'line_total_cents' => 11500,
        'line_order' => 0,
    ]);
    $invoice->forceFill(['status' => InvoiceStatus::Posted, 'posted_at' => now(), 'zatca_status' => ZatcaSubmissionStatus::Queued])->save();

    return $invoice->fresh();
}

function reportedResponse(): array
{
    return ['reportingStatus' => 'REPORTED', 'validationResults' => ['status' => 'PASS', 'warningMessages' => [], 'errorMessages' => []]];
}

function rejectedResponse(): array
{
    return ['reportingStatus' => 'NOT_REPORTED', 'validationResults' => ['status' => 'ERROR', 'warningMessages' => [], 'errorMessages' => [['code' => 'BR-KSA-01', 'message' => 'invalid']]]];
}

function zatca(): ZatcaSubmissionService
{
    return app(ZatcaSubmissionService::class);
}

function chainOf(Company $company): ?ZatcaChain
{
    return ZatcaChain::query()->where('company_id', $company->id)->where('device_key', ZatcaCompanySettings::for($company->fresh())->deviceKey())->first();
}

function expectedPih(string $invoiceHash): string
{
    return base64_encode((string) base64_decode($invoiceHash, true));
}

function legacyPih(string $invoiceHash): string
{
    return base64_encode(bin2hex((string) base64_decode($invoiceHash, true)));
}
