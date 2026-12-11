<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\User;
use App\Services\Contacts\CustomerSpreadsheetImporter;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('downloads an excel template with the importer columns', function () {
    $response = $this->get(route('customers.import-template', ['company' => $this->company->slug]));

    $response->assertOk();
    $response->assertDownload('customers-import-template.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
    file_put_contents($path, $response->streamedContent() ?: $response->getContent());

    $reader = new Reader;
    $reader->open($path);
    $headers = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $headers = $row->toArray();
            break;
        }
        break;
    }
    $reader->close();

    expect($headers[0])->toBe('display_name')
        ->and($headers)->toContain('ccr_number', 'credit_limit', 'billing_district');
});

it('imports customers from a csv, including arabic headers, and skips an existing name', function () {
    Contact::create([
        'display_name' => 'موجود',
        'is_customer' => true,
        'is_active' => true,
    ]);

    $term = PaymentTerm::create(['name' => 'Net 30', 'days' => 30, 'is_active' => true]);

    $csv = "اسم العميل,اسم الشركة,البريد,الجوال,الرقم الضريبي,السجل التجاري,حد الائتمان,أيام الآجل,حد الخصم,مبلغ الضمان,شروط الدفع,الدولة,المدينة,الحي\n"
        ."موجود,قديمة,old@example.com,,,,,,,,,,,\n"
        ."شركة الأفق,الأفق المحدودة,dana@example.com,0555550100,300000000000003,1010123456,2500.00,30,10.5,1000,Net 30,السعودية,الرياض,العليا\n";

    $component = Livewire::test('pages::customers.index', ['company' => $this->company])
        ->set('importFile', UploadedFile::fake()->createWithContent('customers.csv', $csv))
        ->call('previewImport');

    expect($component->get('importErrors'))->toBe([])
        ->and($component->get('importSummary')['skipped_existing'])->toBe(1)
        ->and($component->instance()->importCreatableCount())->toBe(1);

    $component->call('runImport');

    $created = Contact::query()->where('display_name', 'شركة الأفق')->first();

    expect($created)->not->toBeNull()
        ->and($created->is_customer)->toBeTrue()
        ->and($created->company_name)->toBe('الأفق المحدودة')
        ->and($created->email)->toBe('dana@example.com')
        ->and($created->mobile)->toBe('0555550100')
        ->and($created->tax_number)->toBe('300000000000003')
        ->and($created->ccr_number)->toBe('1010123456')
        ->and($created->credit_limit_cents)->toBe(250000)
        ->and($created->credit_days)->toBe(30)
        ->and((float) $created->discount_limit_percent)->toBe(10.5)
        ->and($created->security_amount_cents)->toBe(100000)
        ->and($created->default_terms_id)->toBe($term->id)
        ->and($created->billing_country)->toBe('SA')
        ->and($created->billing_city)->toBe('الرياض')
        ->and($created->billing_district)->toBe('العليا')
        ->and(Contact::query()->where('display_name', 'موجود')->count())->toBe(1);
});

it('imports an xlsx workbook with the profile fields', function () {
    $method = PaymentMethod::create(['name' => 'Wire transfer', 'is_active' => true]);

    $path = tempnam(sys_get_temp_dir(), 'cust').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['display_name', 'first_name', 'last_name', 'job_title', 'phone', 'payment_method', 'credit_limit', 'is_active']));
    $writer->addRow(Row::fromValues(['Harborview', 'Dana', 'Lee', 'Director', '0115550100', 'Wire transfer', 1500.5, 'yes']));
    $writer->close();

    Livewire::test('pages::customers.index', ['company' => $this->company])
        ->set('importFile', UploadedFile::fake()->createWithContent('customers.xlsx', file_get_contents($path)))
        ->call('runImport')
        ->assertHasNoErrors();

    $customer = Contact::query()->where('display_name', 'Harborview')->first();

    expect($customer)->not->toBeNull()
        ->and($customer->first_name)->toBe('Dana')
        ->and($customer->last_name)->toBe('Lee')
        ->and($customer->job_title)->toBe('Director')
        ->and($customer->phone)->toBe('0115550100')
        ->and($customer->preferred_payment_method_id)->toBe($method->id)
        ->and($customer->credit_limit_cents)->toBe(150050)
        ->and($customer->is_active)->toBeTrue();
});

it('creates nothing when a row has an invalid email', function () {
    $csv = "display_name,email\nGood Co,not-an-email\nOther Co,ok@example.com\n";

    Livewire::test('pages::customers.index', ['company' => $this->company])
        ->set('importFile', UploadedFile::fake()->createWithContent('customers.csv', $csv))
        ->call('runImport');

    expect(Contact::query()->count())->toBe(0);
});

it('imports the CustomersBulkUpload workbook columns', function () {
    $path = tempnam(sys_get_temp_dir(), 'bulk').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues([
        'CustomerCode', 'CustomerName', 'CountryCode', 'PrimaryPhone', 'City', 'District', 'PostalCode',
        'StreetName', 'AdditionalStreet', 'BuildingNumber', 'AdditionalNumber', 'VATTaxID', 'GroupVATNumber',
        'CCRNumber', 'Email', 'CreditDays', 'SecurityAmount', 'DiscountLimit', 'AccountCode',
    ]));
    $writer->addRow(Row::fromValues([
        '1', 'شركة تباري كيان المحدودة', 174, '966-0573992939', 'الرياض', 'المونسية', '13422',
        'الطريق الدائري الشرقي الفرعي', '4339', '6894', '4339', '312222716400003', '',
        '7039172908', 'finance@tabarikyan.com', 0, '0.000000', '0.000000', '010101050002',
    ]));
    $writer->addRow(Row::fromValues([
        '2', 'شركة تباري كيان المحدودة', 174, '966-0500000000', 'جدة', 'الشاطيء', '23513',
        '', '', '7216', '3572', '', '',
        '', '', 0, 0, 0, '010101050003',
    ]));
    $writer->close();

    $result = app(CustomerSpreadsheetImporter::class)->commitForCompany($path, $this->company);

    expect($result->hasErrors())->toBeFalse()
        ->and($result->summary['created'])->toBe(2);

    $first = Contact::query()->where('account_no', '1')->first();
    $second = Contact::query()->where('account_no', '2')->first();

    expect($first->display_name)->toBe('شركة تباري كيان المحدودة')
        ->and($first->billing_country)->toBe('SA')
        ->and($first->billing_city)->toBe('الرياض')
        ->and($first->billing_district)->toBe('المونسية')
        ->and($first->billing_street_name)->toBe('الطريق الدائري الشرقي الفرعي')
        ->and($first->billing_building_number)->toBe('6894')
        ->and($first->billing_additional_number)->toBe('4339')
        ->and($first->tax_number)->toBe('312222716400003')
        ->and($first->ccr_number)->toBe('7039172908')
        ->and($first->email)->toBe('finance@tabarikyan.com')
        ->and($first->phone)->toBe('966-0573992939')
        ->and($first->credit_days)->toBe(0)
        ->and($first->security_amount_cents)->toBe(0)
        ->and((float) $first->discount_limit_percent)->toBe(0.0)
        ->and($first->account_code)->toBe('010101050002')
        ->and($first->notes)->toBeNull()
        ->and($second->account_code)->toBe('010101050003')
        ->and($second->display_name)->toBe('شركة تباري كيان المحدودة (2)')
        ->and($second->billing_country)->toBe('SA');
});

it('imports every row of the sample CustomersBulkUpload workbook', function () {
    $path = '/Users/macbookpro/Downloads/CustomersBulkUpload-Sample-Format.xlsx';

    if (! is_file($path)) {
        $this->markTestSkipped('Sample workbook is not on this machine.');
    }

    $result = app(CustomerSpreadsheetImporter::class)->commitForCompany($path, $this->company);

    expect($result->errors)->toBe([])
        ->and($result->summary['created'])->toBe(89)
        ->and(Contact::query()->where('is_customer', true)->count())->toBe(89);
});

it('reads a semicolon-separated csv', function () {
    $path = tempnam(sys_get_temp_dir(), 'semi').'.csv';
    file_put_contents($path, "display_name;email\nSemicolon Co;semi@example.com\n");

    $result = app(CustomerSpreadsheetImporter::class)->commitForCompany($path, $this->company);

    expect($result->hasErrors())->toBeFalse()
        ->and(Contact::query()->where('display_name', 'Semicolon Co')->value('email'))->toBe('semi@example.com');
});
