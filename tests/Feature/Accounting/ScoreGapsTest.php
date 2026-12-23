<?php

use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\CompanyRole;
use App\Enums\CostingMethod;
use App\Enums\Country;
use App\Enums\InvoiceStatus;
use App\Enums\VendorCreditStatus;
use App\Enums\ZatcaDocumentType;
use App\Enums\ZatcaSubmissionStatus;
use App\Hr\Actions\CalculatePayRun;
use App\Hr\Actions\FinalizePayRun;
use App\Hr\Actions\PayPayRun;
use App\Hr\Actions\SaveContract;
use App\Hr\Actions\SaveEmployeeProfile;
use App\Hr\Actions\SavePayRun;
use App\Hr\Enums\ContractType;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\VendorCredit;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Services\Reporting\InventoryReportBuilder;
use App\Services\Tax\SaudiVatReturnCalculator;
use App\Services\Zatca\UblInvoiceBuilder;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaDeliveryGate;
use App\Services\Zatca\ZatcaSubmissionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create([
        'address_country' => Country::SaudiArabia->value,
        'currency_code' => 'SAR',
        'tax_number' => '300000000000003',
        'company_registration_number' => '1010123456',
        'address_building_number' => '1234',
        'address_street_name' => 'King Fahd Road',
        'address_district' => 'Olaya',
        'address_city' => 'Riyadh',
        'address_postal_code' => '12211',
        'locale' => 'ar',
        'features_inventory' => true,
        'features_hr' => true,
        'costing_method' => CostingMethod::WeightedAverage,
    ]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function scoreTaxCode(string $code): TaxCode
{
    return TaxCode::query()->where('code', $code)->first()
        ?? TaxCode::create([
            'code' => $code,
            'name' => $code,
            'rate_basis_points' => $code === 'VAT' ? 1500 : 0,
            'is_recoverable' => $code !== 'EX',
            'is_active' => true,
        ]);
}

it('writes the real VAT rate, exempt category, and national address into ZATCA XML', function () {
    $customer = Contact::create([
        'display_name' => 'Buyer',
        'is_customer' => true,
        'tax_number' => '310175397400003',
        'billing_building_number' => '4321',
        'billing_street_name' => 'Tahlia',
        'billing_district' => 'Sulimaniyah',
        'billing_city' => 'Riyadh',
        'billing_postal_code' => '12244',
    ]);

    $invoice = Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'XML-1',
        'invoice_date' => '2026-03-01',
        'due_date' => '2026-03-08',
        'currency_code' => 'SAR',
        'subtotal_cents' => 10000,
        'tax_cents' => 0,
        'total_cents' => 10000,
    ]);
    $invoice->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->value('id'),
        'description' => 'Exempt service',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 0,
        'line_total_cents' => 10000,
        'tax_code_id' => scoreTaxCode('EX')->id,
        'line_order' => 0,
    ]);

    $xml = app(UblInvoiceBuilder::class)->build(
        $invoice->fresh(['lines.taxCode', 'contact', 'company']),
        ZatcaCompanySettings::for($this->company),
        ZatcaDocumentType::Standard,
        1,
        'pih',
    );

    expect($xml)->toContain('<cbc:ID>E</cbc:ID>')
        ->and($xml)->toContain('<cbc:Percent>0.00</cbc:Percent>')
        ->and($xml)->toContain('<cbc:BuildingNumber>1234</cbc:BuildingNumber>')
        ->and($xml)->toContain('<cbc:BuildingNumber>4321</cbc:BuildingNumber>')
        ->and($xml)->toContain('King Fahd Road')
        ->and($xml)->toContain('1010123456')
        ->and($xml)->not->toContain('<cbc:Percent>15.00</cbc:Percent>');
});

it('keeps the ZATCA counter when the reporting outcome is unknown and reuses it on retry', function () {
    Http::fake([
        '*/invoices/reporting/single' => Http::sequence()
            ->push(['message' => 'unavailable'], 503)
            ->push(['reportingStatus' => 'REPORTED', 'validationResults' => ['errorMessages' => [], 'warningMessages' => []]], 200),
    ]);

    $config = ['config' => zatcaTestOpensslConfig(), 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = openssl_pkey_new($config);
    $csr = openssl_csr_new(['commonName' => 'MEZAN', 'countryName' => 'SA'], $key, $config);
    $cert = openssl_csr_sign($csr, null, $key, 365, $config);
    openssl_pkey_export($key, $privatePem, null, $config);
    openssl_x509_export($cert, $certPem);

    ZatcaCompanySettings::for($this->company)->merge([
        'enabled' => true,
        'seller_name' => 'MEZAN',
        'csid' => 'csid',
        'secret' => 'secret',
        'private_key' => $privatePem,
        'certificate' => $certPem,
    ]);

    $customer = Contact::create(['display_name' => 'Walk-in', 'is_customer' => true]);
    $invoice = Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'ZR-FAIL',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->toDateString(),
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
        'tax_code_id' => scoreTaxCode('VAT')->id,
        'line_order' => 0,
    ]);
    $invoice->forceFill(['status' => InvoiceStatus::Posted, 'posted_at' => now()])->save();

    $failed = app(ZatcaSubmissionService::class)->processPostedInvoice($invoice->fresh());
    expect($failed->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown)
        ->and($failed->zatca_icv)->toBe(1)
        ->and(ZatcaCompanySettings::for($this->company->fresh())->acceptedIcv())->toBe(1);

    $retried = app(ZatcaSubmissionService::class)->processPostedInvoice($failed->fresh());
    expect($retried->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($retried->zatca_icv)->toBe($failed->zatca_icv)
        ->and($retried->zatca_invoice_hash)->toBe($failed->zatca_invoice_hash)
        ->and(ZatcaCompanySettings::for($this->company->fresh())->acceptedIcv())->toBe(1);
});

it('blocks delivery of a standard invoice until ZATCA clears it', function () {
    ZatcaCompanySettings::for($this->company)->merge(['enabled' => true, 'seller_name' => 'MEZAN']);

    $invoice = Invoice::create([
        'contact_id' => Contact::create(['display_name' => 'Buyer', 'is_customer' => true, 'tax_number' => '310175397400003'])->id,
        'invoice_no' => 'CLR-1',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->toDateString(),
        'currency_code' => 'SAR',
    ]);
    $invoice->forceFill([
        'status' => InvoiceStatus::Posted,
        'zatca_document_type' => ZatcaDocumentType::Standard,
        'zatca_status' => ZatcaSubmissionStatus::Queued,
    ])->save();

    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();

    $invoice->forceFill(['zatca_status' => ZatcaSubmissionStatus::Cleared])->save();
    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeTrue();
});

it('builds the Saudi VAT return from posted standard, zero-rated, and exempt sales', function () {
    $customer = Contact::create(['display_name' => 'VAT customer', 'is_customer' => true]);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();

    foreach ([['VAT', 10000, 1500], ['ZR', 4000, 0], ['EX', 2000, 0]] as $i => [$code, $base, $tax]) {
        $invoice = Invoice::create([
            'contact_id' => $customer->id,
            'invoice_no' => 'VAT-'.$i,
            'invoice_date' => '2026-02-10',
            'due_date' => '2026-02-20',
            'currency_code' => 'SAR',
        ]);
        $invoice->lines()->create([
            'account_id' => $income->id,
            'description' => $code,
            'quantity' => '1',
            'unit_price_cents' => $base,
            'line_subtotal_cents' => $base,
            'line_tax_cents' => $tax,
            'line_total_cents' => $base + $tax,
            'tax_code_id' => scoreTaxCode($code)->id,
            'line_order' => 0,
        ]);
        app(InvoicePoster::class)->post($invoice);
    }

    $figures = app(SaudiVatReturnCalculator::class)->forPeriod(
        $this->company,
        CarbonImmutable::parse('2026-02-01'),
        CarbonImmutable::parse('2026-02-28'),
    );

    expect($figures['standard_sales_cents'])->toBe(10000)
        ->and($figures['standard_sales_vat_cents'])->toBe(1500)
        ->and($figures['zero_rated_sales_cents'])->toBe(4000)
        ->and($figures['exempt_sales_cents'])->toBe(2000)
        ->and($figures['net_vat_cents'])->toBe(1500)
        ->and($figures['difference_cents'])->toBe(0);
});

it('values weighted-average stock from item quantity and cost', function () {
    $item = Item::factory()->create([
        'company_id' => $this->company->id,
        'track_inventory' => true,
        'qty_on_hand_cached' => 5,
        'unit_cost_cents_cached' => 200,
    ]);

    $summary = app(InventoryReportBuilder::class)->valuationSummary($this->company->fresh());

    expect($summary['rows']->firstWhere('item_id', $item->id)['value_cents'])->toBe(1000);
});

it('issues stock when a tracked vendor credit is posted and restores it on void', function () {
    $vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $item = Item::factory()->create([
        'company_id' => $this->company->id,
        'name' => 'Bolt',
        'track_inventory' => true,
        'inventory_asset_account_id' => Account::query()->where('subtype', AccountSubtype::Inventory->value)->value('id'),
        'cogs_account_id' => Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->value('id'),
        'expense_account_id' => Account::query()->where('subtype', AccountSubtype::Expense->value)->value('id'),
    ]);

    $bill = \App\Models\Bill::create([
        'contact_id' => $vendor->id,
        'bill_no' => 'B-STOCK',
        'bill_date' => now()->toDateString(),
        'due_date' => now()->toDateString(),
        'currency_code' => 'SAR',
    ]);
    $bill->lines()->create([
        'item_id' => $item->id,
        'account_id' => $item->expense_account_id,
        'description' => 'Bolt',
        'quantity' => '4',
        'unit_price_cents' => 250,
        'line_subtotal_cents' => 1000,
        'line_tax_cents' => 0,
        'line_total_cents' => 1000,
        'line_order' => 0,
    ]);
    app(BillPoster::class)->post($bill);
    expect((float) $item->fresh()->qty_on_hand_cached)->toBe(4.0);

    $credit = VendorCredit::create([
        'contact_id' => $vendor->id,
        'vendor_credit_no' => 'VC-STOCK',
        'vendor_credit_date' => now()->toDateString(),
        'currency_code' => 'SAR',
    ]);
    $credit->lines()->create([
        'item_id' => $item->id,
        'account_id' => $item->inventory_asset_account_id,
        'description' => 'Bolt return',
        'quantity' => '1',
        'unit_price_cents' => 250,
        'line_subtotal_cents' => 250,
        'line_tax_cents' => 0,
        'line_total_cents' => 250,
        'line_order' => 0,
    ]);

    app(VendorCreditPoster::class)->post($credit);
    expect((float) $item->fresh()->qty_on_hand_cached)->toBe(3.0)
        ->and($credit->fresh()->status)->toBe(VendorCreditStatus::Posted);

    app(VendorCreditPoster::class)->void($credit->fresh());
    expect((float) $item->fresh()->qty_on_hand_cached)->toBe(4.0);
});

it('deducts GOSI, posts payroll, and pays net wages from the bank', function () {
    $employee = Contact::create(['display_name' => 'Sara', 'is_employee' => true, 'is_active' => true]);
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $employee->id,
        'employee_number' => 'EMP-9',
        'employment_status' => EmploymentStatus::Active->value,
        'national_id' => '1010101010',
        'id_document_type' => IdDocumentType::NationalId->value,
        'hired_on' => '2020-01-01',
    ]);
    app(SaveContract::class)->handle([
        'employee_profile_id' => $profile->id,
        'contract_type' => ContractType::FullTime->value,
        'starts_on' => '2026-01-01',
        'salary_cents' => 1_000_000,
        'housing_allowance_cents' => 0,
        'currency' => 'SAR',
        'is_active' => true,
    ]);

    $payRun = app(SavePayRun::class)->handle([
        'period_start' => '2026-03-01',
        'period_end' => '2026-03-31',
        'pay_date' => '2026-03-31',
    ]);
    $payRun = app(CalculatePayRun::class)->handle($payRun);
    $line = $payRun->lines->first();

    // Legacy Saudi rate on 10,000: employee 9.75% = 975.00.
    expect($line->employee_gosi_cents)->toBe(97_500)
        ->and($line->net_cents)->toBe(902_500);

    $payRun = app(FinalizePayRun::class)->handle($payRun);
    $entry = JournalEntry::query()->find($payRun->journal_entry_id);
    expect($entry)->not->toBeNull()
        ->and($entry->is_posted)->toBeTrue()
        ->and((int) $entry->lines()->sum('debit_cents'))->toBe((int) $entry->lines()->sum('credit_cents'));

    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    $payRun = app(PayPayRun::class)->handle($payRun, $bank->id);
    expect($payRun->paid_at)->not->toBeNull()
        ->and($payRun->payment_journal_entry_id)->not->toBeNull();
});

it('refuses a manual journal on a parent account', function () {
    $parent = Account::create([
        'code' => '1888',
        'name' => 'Parent cash',
        'subtype' => AccountSubtype::Bank,
        'type' => AccountSubtype::Bank->type(),
        'normal_balance' => AccountSubtype::Bank->type()->normalBalance(),
    ]);
    Account::create([
        'code' => '1889',
        'name' => 'Child cash',
        'subtype' => AccountSubtype::Bank,
        'type' => AccountSubtype::Bank->type(),
        'normal_balance' => AccountSubtype::Bank->type()->normalBalance(),
        'parent_id' => $parent->id,
    ]);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();

    $entry = JournalEntry::create(['entry_no' => 'JE-PARENT', 'entry_date' => '2026-03-01']);
    $entry->lines()->create(['account_id' => $parent->id, 'debit_cents' => 1000, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 1000, 'line_order' => 1]);

    expect(fn () => app(JournalPoster::class)->post($entry))
        ->toThrow(\App\Exceptions\Posting\PostingValidationException::class);

    expect(fn () => app(\App\Actions\Accounting\SaveJournalEntry::class)->handle([
        'entry_date' => '2026-03-01',
        'lines' => [
            ['account_id' => $parent->id, 'debit_cents' => 1000, 'credit_cents' => 0],
            ['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 1000],
        ],
    ]))->toThrow(\Illuminate\Validation\ValidationException::class);
});
