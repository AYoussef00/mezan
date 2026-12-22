<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\Country;
use App\Enums\SalesReceiptStatus;
use App\Enums\VendorCreditStatus;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\SalesReceipt;
use App\Models\SalesReceiptLine;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Services\Tax\SaudiVatReturnCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::SaudiArabia)->create();
    app()->instance('current_company', $this->company);

    $this->bank = Account::where('code', '1000')->firstOrFail();
    $this->income = Account::where('code', '4000')->firstOrFail();
    $this->supplies = Account::where('code', '6040')->firstOrFail();
    $this->vat = TaxCode::where('code', 'VAT')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function saudiReturnFigures(string $start = '2026-01-01', string $end = '2026-01-31'): array
{
    return app(SaudiVatReturnCalculator::class)->forPeriod(
        test()->company, CarbonImmutable::parse($start), CarbonImmutable::parse($end),
    );
}

function saudiReturnLine(Account $account, TaxCode $code, int $base, int $order = 0): array
{
    $tax = $code->taxFor($base);

    return [
        'account_id' => $account->id, 'description' => $code->code,
        'quantity' => '1', 'unit_price_cents' => $base, 'tax_code_id' => $code->id,
        'line_subtotal_cents' => $base, 'line_tax_cents' => $tax,
        'line_total_cents' => $base + $tax, 'line_order' => $order,
    ];
}

it('reconciles cash sales and paid expenses net of vendor credits on their source dates', function () {
    $receipt = SalesReceipt::create([
        'sales_receipt_no' => 'SR-1', 'receipt_date' => '2026-01-01',
        'deposit_to_account_id' => $this->bank->id,
    ]);
    $receipt->lines()->createMany([
        saudiReturnLine($this->income, $this->vat, 10000),
        saudiReturnLine($this->income, TaxCode::where('code', 'ZR')->firstOrFail(), 4000, 1),
        saudiReturnLine($this->income, TaxCode::where('code', 'EX')->firstOrFail(), 2000, 2),
    ]);
    app(SalesReceiptPoster::class)->post($receipt);

    $expense = Expense::create([
        'payment_account_id' => $this->bank->id, 'expense_date' => '2026-01-31', 'payee_name' => 'Stationer',
    ]);
    $expense->lines()->create([
        'account_id' => $this->supplies->id, 'description' => 'Paper', 'amount_cents' => 5000,
        'tax_code_id' => $this->vat->id, 'tax_cents' => 750, 'line_order' => 0,
    ]);
    app(ExpensePoster::class)->post($expense);

    $vendor = Contact::create(['display_name' => 'Stationer', 'is_vendor' => true]);
    $credit = VendorCredit::create([
        'contact_id' => $vendor->id, 'vendor_credit_no' => 'VC-1', 'vendor_credit_date' => '2026-01-31',
    ]);
    $credit->lines()->create(saudiReturnLine($this->supplies, $this->vat, 1000));
    app(VendorCreditPoster::class)->post($credit);

    $opening = VendorCredit::create([
        'contact_id' => $vendor->id, 'vendor_credit_no' => 'OPEN', 'vendor_credit_date' => '2026-01-01',
        'is_opening_balance' => true, 'status' => VendorCreditStatus::Posted,
    ]);
    $opening->lines()->create(saudiReturnLine($this->supplies, $this->vat, 7000));

    foreach (['draft' => '2026-01-15', 'later' => '2026-02-01'] as $number => $date) {
        $other = SalesReceipt::create([
            'sales_receipt_no' => $number, 'receipt_date' => $date, 'deposit_to_account_id' => $this->bank->id,
        ]);
        $other->lines()->create(saudiReturnLine($this->income, $this->vat, 30000));
        if ($number === 'later') {
            app(SalesReceiptPoster::class)->post($other);
        }
    }

    expect(saudiReturnFigures())->toMatchArray([
        'standard_sales_cents' => 10000, 'standard_sales_vat_cents' => 1500,
        'zero_rated_sales_cents' => 4000, 'exempt_sales_cents' => 2000,
        'standard_purchases_cents' => 4000, 'input_vat_cents' => 600,
        'net_vat_cents' => 900, 'vat_payable_balance_cents' => 900, 'difference_cents' => 0,
    ]);
});

it('counts a cheque purchase once and only credits the independently recoverable tax', function () {
    $nonRecoverable = TaxCode::create([
        'code' => 'NR', 'name' => 'Non-recoverable', 'rate_basis_points' => 500,
        'agency_id' => $this->vat->agency_id, 'is_recoverable' => false,
    ]);
    $cheque = Cheque::create([
        'bank_account_id' => $this->bank->id, 'cheque_no' => '1001',
        'cheque_date' => '2026-01-15', 'payee_name' => 'Stationer',
    ]);
    $cheque->lines()->create([
        'account_id' => $this->supplies->id, 'description' => 'Paper', 'amount_cents' => 10000,
        'tax_code_id' => $nonRecoverable->id, 'tax_cents' => 500,
        'secondary_tax_code_id' => $this->vat->id, 'secondary_tax_cents' => 1500, 'line_order' => 0,
    ]);
    app(ChequePoster::class)->post($cheque);

    expect(saudiReturnFigures())->toMatchArray([
        'standard_purchases_cents' => 10000, 'input_vat_cents' => 1500,
        'net_vat_cents' => -1500, 'difference_cents' => 0,
    ]);
});

it('rounds locked FX per document and offsets a void only in its reversal period', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $receipt = SalesReceipt::create([
        'sales_receipt_no' => 'SR-USD', 'receipt_date' => '2026-01-31',
        'deposit_to_account_id' => $this->bank->id, 'currency_code' => 'USD', 'fx_rate' => '3.75',
    ]);
    foreach (range(0, 2) as $order) {
        $receipt->lines()->create(saudiReturnLine($this->income, $this->vat, 7, $order));
    }
    $poster = app(SalesReceiptPoster::class);
    $poster->post($receipt);
    $poster->void($receipt->fresh(), CarbonImmutable::parse('2026-02-01'));

    // 21 × 3.75 = 78.75; 3 × 3.75 = 11.25. Per-line rounding would give 78 and 12.
    expect(saudiReturnFigures())->toMatchArray([
        'standard_sales_cents' => 79, 'standard_sales_vat_cents' => 11, 'difference_cents' => 0,
    ])->and(saudiReturnFigures('2026-02-01', '2026-02-28'))->toMatchArray([
        'standard_sales_cents' => -79, 'standard_sales_vat_cents' => -11, 'difference_cents' => 0,
    ])->and(saudiReturnFigures('2026-01-01', '2026-02-28'))->toMatchArray([
        'standard_sales_cents' => 0, 'standard_sales_vat_cents' => 0, 'difference_cents' => 0,
    ]);
});

it('loads receipt lines in bounded batches without skipping the last receipt', function () {
    $receipts = collect(range(1, 201))->map(fn (int $i) => [
        'company_id' => $this->company->id, 'sales_receipt_no' => 'BATCH-'.$i,
        'receipt_date' => '2026-01-20', 'deposit_to_account_id' => $this->bank->id,
        'status' => SalesReceiptStatus::Posted->value,
    ]);
    foreach ($receipts->chunk(50) as $batch) {
        SalesReceipt::insert($batch->all());
    }
    $line = saudiReturnLine($this->income, $this->vat, 100);
    foreach (SalesReceipt::pluck('id')->chunk(50) as $ids) {
        SalesReceiptLine::insert($ids->map(fn ($id) => ['sales_receipt_id' => $id, ...$line])->all());
    }

    DB::enableQueryLog();
    try {
        $figures = saudiReturnFigures();
        $lineQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'sales_receipt_lines'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($figures['standard_sales_cents'])->toBe(20100)
        ->and($figures['standard_sales_vat_cents'])->toBe(3015)
        ->and($lineQueries->count())->toBeGreaterThan(1)->toBeLessThan(10);
});
