<?php

use App\Actions\Sales\ConvertEstimateToInvoice;
use App\Actions\Sales\ReleaseEstimateFromInvoice;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\EstimateStatus;
use App\Enums\JurisdictionCapability;
use App\Enums\StockAdjustmentReason;
use App\Jobs\Zatca\SubmitZatcaCreditMemoJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\StockAdjustmentPoster;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average']);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Acme Corp', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('releases the estimate when its converted invoice is voided', function () {
    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id,
        'estimate_no' => null,
        'estimate_date' => $this->company->currentDateTime()->toDateString(),
        'expires_on' => null,
        'terms_id' => null,
        'memo' => null,
        'customer_message' => null,
        'lines' => [[
            'item_id' => null,
            'account_id' => $this->income->id,
            'description' => 'Service',
            'quantity' => '1',
            'unit_price_cents' => 10000,
            'tax_code_id' => null,
        ]],
    ]);

    $invoice = app(ConvertEstimateToInvoice::class)->handle($estimate);
    app(InvoicePoster::class)->post($invoice);

    expect($estimate->fresh()->status)->toBe(EstimateStatus::Converted)
        ->and($estimate->fresh()->converted_invoice_id)->toBe($invoice->id);

    app(InvoicePoster::class)->void($invoice->fresh());

    $estimate->refresh();
    expect($estimate->converted_invoice_id)->toBeNull()
        ->and($estimate->status)->toBe(EstimateStatus::Accepted)
        ->and($estimate->status->canConvert())->toBeTrue();
});

it('releases the estimate when a draft converted invoice is deleted', function () {
    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id,
        'estimate_no' => null,
        'estimate_date' => $this->company->currentDateTime()->toDateString(),
        'expires_on' => null,
        'terms_id' => null,
        'memo' => null,
        'customer_message' => null,
        'lines' => [[
            'item_id' => null,
            'account_id' => $this->income->id,
            'description' => 'Service',
            'quantity' => '1',
            'unit_price_cents' => 5000,
            'tax_code_id' => null,
        ]],
    ]);

    $invoice = app(ConvertEstimateToInvoice::class)->handle($estimate);
    app(ReleaseEstimateFromInvoice::class)->handle($invoice);
    $invoice->lines()->delete();
    $invoice->delete();

    expect($estimate->fresh()->converted_invoice_id)->toBeNull()
        ->and($estimate->fresh()->status)->toBe(EstimateStatus::Accepted);
});

it('persists the source invoice on a credit memo and restores inventory on post', function () {
    $inventoryAsset = Account::query()->where('subtype', AccountSubtype::Inventory->value)->first();
    $cogs = Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->first();

    $item = Item::factory()->tracked()->create([
        'income_account_id' => $this->income->id,
        'inventory_asset_account_id' => $inventoryAsset->id,
        'cogs_account_id' => $cogs->id,
    ]);

    $adjustment = StockAdjustment::create([
        'adjustment_no' => 'ADJ-'.uniqid(),
        'adjustment_date' => now()->toDateString(),
        'reason' => StockAdjustmentReason::OpeningBalance,
    ]);
    $adjustment->lines()->create(['item_id' => $item->id, 'qty_change' => '12', 'unit_cost_cents' => 400, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($adjustment->fresh('lines.item'));

    // A physical return must point to an actual issue, not just a posted header.
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'INV-GAP-1',
        'invoice_date' => now()->toDateString(),
        'lines' => [[
            'item_id' => $item->id,
            'account_id' => $this->income->id,
            'quantity' => '2',
            'unit_price_cents' => 500,
        ]],
    ]);
    app(InvoicePoster::class)->post($invoice);
    expect((float) $item->fresh()->qty_on_hand_cached)->toBe(10.0);

    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id,
        'source_invoice_id' => $invoice->id,
        'credit_memo_no' => null,
        'credit_memo_date' => now()->toDateString(),
        'memo' => 'Return',
        'customer_message' => null,
        'lines' => [[
            'item_id' => $item->id,
            'account_id' => $this->income->id,
            'description' => 'Returned widget',
            'quantity' => '2',
            'unit_price_cents' => 500,
            'tax_code_id' => null,
        ]],
    ]);

    expect($memo->source_invoice_id)->toBe($invoice->id)
        ->and($memo->lines->sole()->source_invoice_line_id)->toBe($invoice->lines->sole()->id);

    app(CreditMemoPoster::class)->post($memo->fresh('lines.item'));

    expect((float) $item->fresh()->qty_on_hand_cached)->toBe(12.0)
        ->and($memo->fresh()->sourceInvoice?->id)->toBe($invoice->id);
});

it('skips ZATCA queue when the jurisdiction does not support e-invoicing', function () {
    Queue::fake();

    // Default factory company is typically non-Saudi — posting should not queue ZATCA.
    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id,
        'credit_memo_no' => null,
        'credit_memo_date' => now()->toDateString(),
        'memo' => null,
        'customer_message' => null,
        'lines' => [[
            'item_id' => null,
            'account_id' => $this->income->id,
            'description' => 'Credit',
            'quantity' => '1',
            'unit_price_cents' => 1000,
            'tax_code_id' => null,
        ]],
    ]);

    app(CreditMemoPoster::class)->post($memo->fresh('lines'));

    if ($this->company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
        Queue::assertPushed(SubmitZatcaCreditMemoJob::class);
    } else {
        Queue::assertNotPushed(SubmitZatcaCreditMemoJob::class);
        expect($memo->fresh()->zatca_status)->toBeNull();
    }
});
