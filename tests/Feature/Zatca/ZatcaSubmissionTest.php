<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Enums\ZatcaDocumentType;
use App\Enums\ZatcaSubmissionStatus;
use App\Jobs\Zatca\SubmitZatcaInvoiceJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Posting\InvoicePoster;
use App\Services\Zatca\InvoiceHashCalculator;
use App\Services\Zatca\TlvQrEncoder;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaDocumentTypeResolver;
use App\Services\Zatca\ZatcaSubmissionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'SA',
        'currency_code' => 'SAR',
        'tax_number' => '300000000000003',
        'name' => 'MEZAN Saudi',
        'legal_name' => 'MEZAN Saudi LLC',
        'timezone' => 'Asia/Riyadh',
    ]);
    app()->instance('current_company', $this->company);

    ZatcaCompanySettings::for($this->company)->merge([
        'enabled' => true,
        'seller_name' => 'MEZAN Saudi LLC',
        'environment' => 'simulation',
    ]);

    $this->customer = Contact::create([
        'display_name' => 'Walk-in Customer',
        'is_customer' => true,
    ]);

    $this->incomeAccount = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function zatcaTestKeyMaterial(): array
{
    $config = [
        'config' => zatcaTestOpensslConfig(),
        'digest_alg' => 'sha256',
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ];

    $privateKey = openssl_pkey_new($config);
    expect($privateKey)->not->toBeFalse();

    $csr = openssl_csr_new([
        'commonName' => 'MEZAN-TEST-EGS',
        'organizationName' => 'MEZAN Saudi LLC',
        'countryName' => 'SA',
    ], $privateKey, $config);

    $cert = openssl_csr_sign($csr, null, $privateKey, 365, $config);
    expect($cert)->not->toBeFalse();

    $privatePem = '';
    $certPem = '';
    openssl_pkey_export($privateKey, $privatePem, null, $config);
    openssl_x509_export($cert, $certPem);

    return [
        'private_key' => $privatePem,
        'certificate' => $certPem,
    ];
}

it('builds local TLV QR and XML when a Saudi invoice is processed without CSID', function () {
    $invoice = Invoice::create([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'SA-001',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'SAR',
    ]);

    $invoice->lines()->create([
        'account_id' => $this->incomeAccount->id,
        'description' => 'Service',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 1500,
        'line_total_cents' => 11500,
        'line_order' => 0,
    ]);
    $invoice->forceFill([
        'status' => InvoiceStatus::Posted,
        'posted_at' => now(),
        'subtotal_cents' => 10000,
        'tax_cents' => 1500,
        'total_cents' => 11500,
    ])->save();

    $result = app(ZatcaSubmissionService::class)->processPostedInvoice($invoice->fresh());

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::LocalOnly)
        ->and($result->zatca_document_type)->toBe(ZatcaDocumentType::Simplified)
        ->and($result->zatca_qr)->not->toBeEmpty()
        ->and($result->zatca_invoice_hash)->not->toBeEmpty()
        ->and($result->uuid)->not->toBeEmpty()
        ->and($result->zatca_icv)->toBe(1);

    $tags = app(TlvQrEncoder::class)->decode((string) $result->zatca_qr);
    expect($tags[1])->toBe('MEZAN Saudi LLC')
        ->and($tags[2])->toBe('300000000000003')
        ->and($tags[4])->toBe('115.00')
        ->and($tags[5])->toBe('15.00');

    $storedPih = ZatcaCompanySettings::for($this->company->fresh())->previousInvoiceHash();
    expect($storedPih)->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH);
});

it('queues a ZATCA job when posting a Saudi invoice', function () {
    Queue::fake();

    $invoice = Invoice::create([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'SA-002',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'SAR',
    ]);

    $invoice->lines()->create([
        'account_id' => $this->incomeAccount->id,
        'description' => 'Service',
        'quantity' => '1',
        'unit_price_cents' => 5000,
        'line_subtotal_cents' => 5000,
        'line_tax_cents' => 0,
        'line_total_cents' => 5000,
        'line_order' => 0,
    ]);

    app(InvoicePoster::class)->post($invoice);

    Queue::assertPushed(SubmitZatcaInvoiceJob::class, fn ($job) => $job->invoiceId === $invoice->id);
    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Queued);
});

it('reports signed simplified invoices to Fatoora when CSID credentials are configured', function () {
    Http::fake([
        '*/invoices/reporting/single' => Http::response([
            'reportingStatus' => 'REPORTED',
            'validationResults' => ['warningMessages' => [], 'errorMessages' => []],
        ], 200),
    ]);

    $keys = zatcaTestKeyMaterial();

    ZatcaCompanySettings::for($this->company)->merge([
        'enabled' => true,
        'csid' => 'test-csid-token',
        'secret' => 'test-secret',
        'private_key' => $keys['private_key'],
        'certificate' => $keys['certificate'],
    ]);

    $invoice = Invoice::create([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'SA-003',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'SAR',
        'subtotal_cents' => 10000,
        'tax_cents' => 1500,
        'total_cents' => 11500,
    ]);
    $invoice->lines()->create([
        'account_id' => $this->incomeAccount->id,
        'description' => 'Service',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 1500,
        'line_total_cents' => 11500,
        'line_order' => 0,
    ]);

    $invoice->forceFill(['status' => InvoiceStatus::Posted, 'posted_at' => now()])->save();
    $result = app(ZatcaSubmissionService::class)->processPostedInvoice($invoice->fresh());

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($result->zatca_document_type)->toBe(ZatcaDocumentType::Simplified)
        ->and($result->zatca_submitted_at)->not->toBeNull();

    $tags = app(TlvQrEncoder::class)->decode((string) $result->zatca_qr);
    expect($tags)->toHaveKey(6)->toHaveKey(7)->toHaveKey(8);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/invoices/reporting/single'));
});

it('clears standard B2B invoices when the buyer has a VAT number', function () {
    Http::fake([
        '*/invoices/clearance/single' => zatcaClearanceAccepts(),
    ]);

    $keys = zatcaTestKeyMaterial();
    ZatcaCompanySettings::for($this->company)->merge([
        'enabled' => true,
        'csid' => 'test-csid-token',
        'secret' => 'test-secret',
        'private_key' => $keys['private_key'],
        'certificate' => $keys['certificate'],
    ]);

    $buyer = Contact::create([
        'display_name' => 'Buyer Co',
        'is_customer' => true,
        'tax_number' => '310175397400003',
        'billing_line1' => 'King Fahd Rd',
        'billing_city' => 'Riyadh',
        'billing_postal_code' => '12345',
    ]);

    $invoice = Invoice::create([
        'contact_id' => $buyer->id,
        'invoice_no' => 'SA-B2B-001',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'SAR',
        'subtotal_cents' => 10000,
        'tax_cents' => 1500,
        'total_cents' => 11500,
    ]);
    $invoice->lines()->create([
        'account_id' => $this->incomeAccount->id,
        'description' => 'B2B Service',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 1500,
        'line_total_cents' => 11500,
        'line_order' => 0,
    ]);

    $invoice->forceFill(['status' => InvoiceStatus::Posted, 'posted_at' => now()])->save();
    $result = app(ZatcaSubmissionService::class)->processPostedInvoice($invoice->fresh());

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::Cleared)
        ->and($result->zatca_document_type)->toBe(ZatcaDocumentType::Standard);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/invoices/clearance/single'));
});

it('holds standard invoices for manual intervention when CSID credentials are missing', function () {
    $buyer = Contact::create([
        'display_name' => 'Buyer Co',
        'is_customer' => true,
        'tax_number' => '310175397400003',
    ]);

    $invoice = Invoice::create([
        'contact_id' => $buyer->id,
        'invoice_no' => 'SA-B2B-002',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'SAR',
        'subtotal_cents' => 10000,
        'tax_cents' => 1500,
        'total_cents' => 11500,
    ]);
    $invoice->lines()->create([
        'account_id' => $this->incomeAccount->id,
        'description' => 'B2B Service',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 1500,
        'line_total_cents' => 11500,
        'line_order' => 0,
    ]);

    $invoice->forceFill(['status' => InvoiceStatus::Posted, 'posted_at' => now()])->save();
    $result = app(ZatcaSubmissionService::class)->processPostedInvoice($invoice->fresh());

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($result->zatca_response['reason'] ?? null)->toBe('standard_requires_csid')
        ->and($result->zatca_chain_id)->toBeNull()
        ->and(ZatcaCompanySettings::for($this->company->fresh())->acceptedIcv())->toBe(0);
});

it('resolves simplified vs standard from buyer VAT', function () {
    $resolver = app(ZatcaDocumentTypeResolver::class);

    $b2c = Invoice::create([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'T-1',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->toDateString(),
        'currency_code' => 'SAR',
    ]);
    expect($resolver->resolve($b2c))->toBe(ZatcaDocumentType::Simplified);

    $buyer = Contact::create([
        'display_name' => 'Vat Buyer',
        'is_customer' => true,
        'tax_number' => '300000000000003',
    ]);
    $b2b = Invoice::create([
        'contact_id' => $buyer->id,
        'invoice_no' => 'T-2',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->toDateString(),
        'currency_code' => 'SAR',
    ]);
    expect($resolver->resolve($b2b))->toBe(ZatcaDocumentType::Standard);
});

it('shows the ZATCA settings page for a Saudi owner', function () {
    $user = User::factory()->create();
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($user)
        ->get(route('settings.zatca', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('data-test="zatca-settings"', false)
        ->assertSee('data-test="zatca-step-profile"', false);
});
