<?php

use App\Actions\Sales\SaveFormStyle;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\InvoiceLayout;
use App\Hr\Actions\CalculatePayRun;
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
use App\Models\User;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Support\Locales;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->user = User::factory()->create(['locale' => 'ar']);
    $this->company = Company::factory()->create([
        'locale' => 'ar',
        'currency_code' => 'SAR',
        'address_country' => Country::SaudiArabia->value,
        'features_hr' => true,
    ]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
    Locales::apply('ar');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Locales::apply('en');
});

it('shows Saudi chart and payroll accounts in Arabic', function () {
    $bank = Account::query()->where('name', 'Bank Account')->first()
        ?? Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();

    $gosi = Account::query()->where('name', 'GOSI Payable')->first();
    $wages = Account::query()->where('name', 'Salaries and Wages')->first();

    if ($gosi === null) {
        $gosi = Account::query()->where('subtype', AccountSubtype::CurrentLiability->value)->firstOrFail();
        $gosi->update(['name' => 'GOSI Payable']);
    }
    if ($wages === null) {
        $wages = Account::query()->where('subtype', AccountSubtype::Expense->value)->firstOrFail();
        $wages->update(['name' => 'Salaries and Wages']);
    }

    expect($bank->displayName())->toBe('الحساب البنكي')
        ->and($gosi->displayName())->toBe('التأمينات الاجتماعية مستحقة')
        ->and($wages->displayName())->toBe('الرواتب والأجور')
        ->and(Locales::name('Net Pay Payable'))->toBe('صافي الأجور مستحق')
        ->and(Locales::name('Employer GOSI Expense'))->toBe('مصروف تأمينات صاحب العمل');

    $this->get(route('accounts.index', $this->company))
        ->assertOk()
        ->assertSee('الحساب البنكي', false)
        ->assertDontSee('>Bank Account<', false);
});

it('renders the human resources screens in Arabic', function () {
    $this->get(route('hr.index', $this->company))
        ->assertOk()
        ->assertSee('الموارد البشرية', false)
        ->assertSee('ملفات الموظفين', false)
        ->assertDontSee('Human Resources', false);

    $this->get(route('hr.employees.index', $this->company))
        ->assertOk()
        ->assertSee('الرقم الوظيفي', false);

    $this->get(route('hr.payroll.index', $this->company))
        ->assertOk()
        ->assertSee('مسيرات الرواتب', false);
});

it('prints an Arabic payslip with employer contributions and local dates', function () {
    $employee = Contact::create([
        'display_name' => 'نورة',
        'is_employee' => true,
        'is_active' => true,
    ]);

    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $employee->id,
        'employee_number' => 'EMP-AR-1',
        'employment_status' => EmploymentStatus::Active->value,
        'id_document_type' => IdDocumentType::NationalId->value,
        'national_id' => '1098765432',
        'hired_on' => '2026-01-01',
    ]);

    app(SaveContract::class)->handle([
        'employee_profile_id' => $profile->id,
        'contract_type' => ContractType::FullTime->value,
        'starts_on' => '2026-01-01',
        'salary_cents' => 500_000,
        'housing_allowance_cents' => 125_000,
        'transport_allowance_cents' => 0,
        'other_allowance_cents' => 0,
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

    $this->get(route('hr.payslips.print', [$this->company, $line]))
        ->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee('قسيمة راتب', false)
        ->assertSee('الراتب الأساسي', false)
        ->assertSee('بدل سكن', false)
        ->assertSee('حصة الموظف في التأمينات', false)
        ->assertSee('حصة صاحب العمل في التأمينات', false)
        ->assertSee('31/03/2026', false)
        ->assertSee(\App\Support\Locales::hijriDate('2026-03-31', $this->company), false)
        ->assertSee('ر.س', false)
        ->assertDontSee('Basic salary', false);
});

it('reverses airy and mono invoice columns for Arabic documents', function (InvoiceLayout $layout) {
    $customer = Contact::create([
        'display_name' => 'عميل',
        'is_customer' => true,
        'locale' => 'ar',
    ]);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();
    $invoice = Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'INV-RTL-1',
        'invoice_date' => CarbonImmutable::create(2026, 3, 4),
        'due_date' => CarbonImmutable::create(2026, 4, 4),
    ]);
    $invoice->lines()->create([
        'account_id' => $income->id,
        'description' => 'استشارة',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 0,
        'line_total_cents' => 10000,
        'line_order' => 0,
    ]);

    app(SaveFormStyle::class)->handle([
        'name' => $layout->value,
        'layout' => $layout,
        'is_default' => true,
        'is_active' => true,
    ]);

    $html = app(InvoicePdfRenderer::class)->html($this->company->fresh(), $invoice->fresh(['contact']));

    expect($html)
        ->toContain('dir="rtl"')
        ->toContain('direction: rtl')
        ->toContain('فاتورة')
        ->and($html)->toContain('table { direction: rtl; }');
})->with([
    'airy' => InvoiceLayout::Airy,
    'mono' => InvoiceLayout::Mono,
]);

it('prints the trial balance PDF chrome in Arabic and right to left', function () {
    $html = view('pdf.reports.trial-balance', [
        'company' => $this->company,
        'asOf' => '2026-12-31',
        'title' => 'Trial Balance',
        'report' => [
            'rows' => [[
                'code' => '1000',
                'name' => 'الحساب البنكي',
                'type' => 'أصل',
                'debit' => 10000,
                'credit' => 0,
            ]],
            'totals' => ['debit' => 10000, 'credit' => 10000],
        ],
    ])->render();

    expect($html)
        ->toContain('dir="rtl"')
        ->toContain('ميزان المراجعة')
        ->toContain('رمز')
        ->toContain('الحساب')
        ->toContain('مدين')
        ->toContain('اعتباراً من')
        ->toContain('31/12/2026')
        ->toContain(\App\Support\Locales::hijriDate('2026-12-31', $this->company))
        ->and($html)->not->toContain('>Trial Balance<');
});

it('prints Saudi staff dates in day-month order on the invoice list', function () {
    $customer = Contact::create([
        'display_name' => 'عميل القائمة',
        'is_customer' => true,
        'locale' => 'ar',
    ]);
    Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'INV-DATE-1',
        'invoice_date' => CarbonImmutable::create(2026, 12, 19),
        'due_date' => CarbonImmutable::create(2026, 12, 26),
    ]);

    $this->get(route('invoices.index', $this->company))
        ->assertOk()
        ->assertSee('19/12/2026', false)
        ->assertSee('26/12/2026', false);
});

it('translates system journal memos on the journal list', function () {
    expect(Locales::memo('Invoice INV-000001 — عميل التحقق'))->toBe('الفاتورة INV-000001 — عميل التحقق')
        ->and(Locales::memo('Payroll 2026-12-01 to 2026-12-31'))->toBe('رواتب 01/12/2026 إلى 31/12/2026')
        ->and(Locales::memo('Opening balance'))->toBe('الرصيد الافتتاحي');
});

it('keeps Canadian English report dates in ISO form', function () {
    app()->forgetInstance('current_company');
    Locales::apply('en');

    $company = Company::factory()->create();
    expect(Locales::displayDate('2026-12-19', $company))->toBe('2026-12-19')
        ->and(Locales::hijriDate('2026-12-19', $company))->toBeNull();
});
