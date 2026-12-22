<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Account;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\VendorCreditPoster;

beforeEach(function () {
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average']);
    app()->instance('current_company', $this->company);
    $user = User::factory()->create();
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($user);
    $this->date = $this->company->currentDateTime()->subDays(10)->toDateString();
    $this->customer = Contact::factory()->customer()->create();
    $this->vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $account = fn (AccountSubtype $type) => Account::where('subtype', $type->value)->firstOrFail()->id;
    $this->cash = $account(AccountSubtype::UndepositedFunds);
    $this->bank = $account(AccountSubtype::Bank);
    $this->item = Item::factory()->tracked()->create([
        'is_active' => true,
        'income_account_id' => $account(AccountSubtype::Income),
        'expense_account_id' => $account(AccountSubtype::Expense),
        'inventory_asset_account_id' => $account(AccountSubtype::Inventory),
        'cogs_account_id' => $account(AccountSubtype::CostOfGoodsSold),
    ]);
    $this->purchase = [
        'item_id' => $this->item->id, 'account_id' => $this->item->expense_account_id,
        'warehouse_id' => Warehouse::create(['code' => 'EAST', 'name' => 'East'])->id,
        'quantity' => '1', 'unit_price_cents' => 100,
    ];
    $this->sale = ['account_id' => $this->item->income_account_id, 'unit_price_cents' => 250] + $this->purchase;
    $this->billData = ['contact_id' => $this->vendor->id, 'bill_date' => $this->date];
    $this->invoiceData = ['contact_id' => $this->customer->id, 'invoice_date' => $this->date];
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('dates and links every stock reversal to the reversing journal without rewriting the original period', function (string $method) {
    $this->company->update(['costing_method' => $method]);
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [['quantity' => '6'] + $this->purchase]]);
    app(BillPoster::class)->post($bill);
    $credit = app(SaveVendorCredit::class)->handle([
        'contact_id' => $this->vendor->id, 'vendor_credit_date' => $this->date,
        'lines' => [['source_bill_line_id' => $bill->lines->sole()->id] + $this->purchase],
    ]);
    app(VendorCreditPoster::class)->post($credit);
    $invoice = app(SaveInvoice::class)->handle($this->invoiceData + ['lines' => [['quantity' => '2'] + $this->sale]]);
    app(InvoicePoster::class)->post($invoice);
    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => $this->date, 'source_invoice_id' => $invoice->id,
        'lines' => [['source_invoice_line_id' => $invoice->lines->sole()->id, 'return_to_stock' => true] + $this->sale],
    ]);
    app(CreditMemoPoster::class)->post($memo);
    $receipt = app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->customer->id, 'receipt_date' => $this->date,
        'deposit_to_account_id' => $this->cash, 'lines' => [$this->sale],
    ]);
    app(SalesReceiptPoster::class)->post($receipt);

    $asset = Account::findOrFail($this->item->inventory_asset_account_id);
    $cogs = Account::findOrFail($this->item->cogs_account_id);
    expect($asset->balance_cents)->toBe(300)->and($cogs->balance_cents)->toBe(200);

    $voidDate = $this->company->currentDateTime()->subDay();
    foreach ([
        [$receipt, SalesReceiptPoster::class], [$memo, CreditMemoPoster::class],
        [$invoice, InvoicePoster::class], [$credit, VendorCreditPoster::class], [$bill, BillPoster::class],
    ] as [$doc, $poster]) {
        $original = StockMovement::where('journal_entry_id', $doc->journal_entry_id)->sole();
        $date = $doc === $bill ? null : $voidDate;
        app($poster)->void($doc, $date);
        $reversal = JournalEntry::where('reverses_entry_id', $doc->journal_entry_id)->sole();
        $undo = StockMovement::where('reversal_of_movement_id', $original->id)->sole();
        expect($reversal->entry_date->toDateString())->toBe(($date ?? $this->company->currentDateTime())->toDateString())
            ->and($undo->movement_date->toDateString())->toBe($reversal->entry_date->toDateString())
            ->and($undo->journal_entry_id)->toBe($reversal->id)
            ->and($undo->source_line_id)->toBe($original->source_line_id)
            ->and($undo->warehouse_id)->toBe($original->warehouse_id)
            ->and($undo->total_cost_cents)->toBe(-$original->total_cost_cents)
            ->and((float) $undo->qty_change)->toBe(-(float) $original->qty_change)
            ->and($asset->fresh()->balance_cents)->toBe(StockBalance::where('item_id', $this->item->id)->sole()->value_cents);
    }

    expect((int) StockMovement::whereDate('movement_date', $this->date)->sum('total_cost_cents'))->toBe(300)
        ->and($asset->fresh()->balance_cents)->toBe(0)->and($cogs->fresh()->balance_cents)->toBe(0);
})->with(['fifo', 'weighted_average']);

it('rolls the journal reversal back when consumed FIFO stock cannot be removed', function () {
    $this->company->update(['costing_method' => 'fifo']);
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [$this->purchase]]);
    $entry = app(BillPoster::class)->post($bill);
    $invoice = app(SaveInvoice::class)->handle($this->invoiceData + ['lines' => [$this->sale]]);
    app(InvoicePoster::class)->post($invoice);

    expect(fn () => app(BillPoster::class)->void($bill))->toThrow(RuntimeException::class, 'FIFO layer')
        ->and($entry->fresh()->reversed_by_entry_id)->toBeNull()
        ->and($bill->fresh()->status)->toBe(BillStatus::Posted)
        ->and(JournalEntry::where('reverses_entry_id', $entry->id)->exists())->toBeFalse()
        ->and(StockMovement::count())->toBe(2);
});

it('allocates the grouped FX debit to stock and leaves return rounding in cost variance', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    $this->vendor->update(['currency_code' => 'USD']);
    $buy = ['unit_price_cents' => 101] + $this->purchase;
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [$buy, $buy]]);
    $bill->update(['fx_rate' => '1.50']);
    $entry = app(BillPoster::class)->post($bill);
    expect($entry->lines->sum('debit_cents'))->toBe(303)
        ->and((int) StockMovement::sum('total_cost_cents'))->toBe(303);

    $sellBack = ['unit_price_cents' => 103] + $this->purchase;
    $credit = app(SaveVendorCredit::class)->handle([
        'contact_id' => $this->vendor->id, 'vendor_credit_date' => $this->date, 'lines' => [$sellBack, $sellBack],
    ]);
    $credit->update(['fx_rate' => '1.50']);
    $entry = app(VendorCreditPoster::class)->post($credit);
    expect($entry->lines->sum('foreign_credit_cents') - $entry->lines->sum('foreign_debit_cents'))->toBe(0)
        ->and($entry->lines->where('account_id', $this->item->inventory_asset_account_id)->sum('credit_cents'))->toBe(303)
        ->and($entry->lines->where('account_id', $this->item->cogs_account_id)->sum('credit_cents'))->toBe(6)
        ->and((int) StockMovement::sum('total_cost_cents'))->toBe(0);
});

it('reverses nonrecoverable purchase tax as cost, not an input tax credit', function () {
    $gst = TaxCode::where('code', 'GST')->firstOrFail();
    $duty = TaxCode::create([
        'code' => 'DUTY', 'name' => 'Duty', 'rate_basis_points' => 1000,
        'agency_id' => $gst->agency_id, 'is_recoverable' => false,
    ]);
    $tracked = ['secondary_tax_code_id' => $duty->id] + $this->purchase;
    $service = ['account_id' => $this->item->expense_account_id, 'quantity' => '1', 'unit_price_cents' => 200, 'tax_code_id' => $duty->id];
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [$tracked, $service]]);
    app(BillPoster::class)->post($bill);
    $credit = app(SaveVendorCredit::class)->handle([
        'contact_id' => $this->vendor->id, 'vendor_credit_date' => $this->date, 'lines' => [$tracked, $service],
    ]);
    $entry = app(VendorCreditPoster::class)->post($credit);
    expect($entry->lines->where('account_id', $gst->agency->payable_account_id))->toBeEmpty()
        ->and($entry->lines->where('account_id', $this->item->expense_account_id)->sum('credit_cents'))->toBe(220)
        ->and($entry->lines->where('account_id', $this->item->inventory_asset_account_id)->sum('credit_cents'))->toBe(110)
        ->and($entry->lines->where('account_id', $this->item->cogs_account_id))->toBeEmpty();
});

it('checks a filed tax agency even when used only as the secondary tax', function () {
    $gst = TaxCode::where('code', 'GST')->firstOrFail();
    TaxReturn::create([
        'tax_agency_id' => $gst->agency_id, 'tax_return_no' => 'TR-LOCK',
        'period_start' => $this->date, 'period_end' => $this->date, 'status' => TaxReturnStatus::Filed,
    ]);
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [['secondary_tax_code_id' => $gst->id] + $this->purchase]]);
    expect(fn () => app(BillPoster::class)->post($bill))->toThrow(TaxPeriodFiledException::class)
        ->and($bill->fresh()->journal_entry_id)->toBeNull()->and(StockMovement::count())->toBe(0);
});

it('reopens both applied and reconciled balances exactly once when voiding a payment', function (bool $sale) {
    $line = ['quantity' => '1', 'unit_price_cents' => 1000];
    if ($sale) {
        $doc = app(SaveInvoice::class)->handle($this->invoiceData + ['lines' => [$line + ['account_id' => $this->item->income_account_id]]]);
        app(InvoicePoster::class)->post($doc);
        $payment = CustomerReceipt::create([
            'contact_id' => $this->customer->id, 'receipt_no' => 'R1', 'receipt_date' => $this->date,
            'deposit_to_account_id' => $this->cash, 'amount_cents' => 1000,
        ]);
        $payment->applications()->create(['invoice_id' => $doc->id, 'amount_cents' => 800]);
        $poster = app(ReceiptPoster::class);
    } else {
        $doc = app(SaveBill::class)->handle($this->billData + ['lines' => [$line + ['account_id' => $this->item->expense_account_id]]]);
        app(BillPoster::class)->post($doc);
        $payment = BillPayment::create([
            'contact_id' => $this->vendor->id, 'payment_type' => BillType::Vendor, 'payment_no' => 'P1',
            'payment_date' => $this->date, 'paid_from_account_id' => $this->bank, 'amount_cents' => 1000,
        ]);
        $payment->applications()->create(['bill_id' => $doc->id, 'amount_cents' => 800]);
        $poster = app(BillPaymentPoster::class);
    }

    $entry = $poster->post($payment);
    $stale = $payment->fresh(['journalEntry.lines', 'applications']);
    $closed = $sale ? app(InvoiceReconciler::class)->reconcileInvoice($doc->fresh()) : app(BillReconciler::class)->reconcileBill($doc->fresh());
    expect($closed)->toBe(200)->and($doc->fresh()->balanceCents())->toBe(0);
    $poster->void($payment);
    expect($doc->fresh()->balanceCents())->toBe(1000)
        ->and($doc->fresh()->status)->toBe($sale ? InvoiceStatus::Posted : BillStatus::Posted)
        ->and(fn () => $poster->void($stale))->toThrow(RuntimeException::class, 'already voided')
        ->and(JournalEntry::where('reverses_entry_id', $entry->id)->count())->toBe(1);
})->with(['customer receipt' => [true], 'bill payment' => [false]]);

it('keeps a posted customer receipt intact until its deposit is voided', function () {
    $receipt = CustomerReceipt::create([
        'contact_id' => $this->customer->id, 'receipt_no' => 'R1', 'receipt_date' => $this->date,
        'deposit_to_account_id' => $this->cash, 'amount_cents' => 1000,
    ]);
    $poster = app(ReceiptPoster::class);
    $entry = $poster->post($receipt);
    $deposit = Deposit::create(['bank_account_id' => $this->bank, 'deposit_no' => 'D1', 'deposit_date' => $this->date]);
    $deposit->lines()->create(['customer_receipt_id' => $receipt->id, 'amount_cents' => 1000, 'line_order' => 0]);
    app(DepositPoster::class)->post($deposit);
    expect(fn () => $poster->void($receipt))->toThrow(PostingValidationException::class)
        ->and($entry->fresh()->reversed_by_entry_id)->toBeNull();
    app(DepositPoster::class)->void($deposit->fresh());
    $poster->void($receipt);
    expect($entry->fresh()->reversed_by_entry_id)->not->toBeNull();
});
