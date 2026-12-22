<?php

use App\Actions\Sales\FulfillSalesOrder;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\SalesOrderStatus;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemUnit;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average']);
    app()->instance('current_company', $this->company);
    $user = User::factory()->create();
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($user);
    $this->main = WarehouseAccess::main($this->company->id);
    $this->branch = Warehouse::create(['code' => 'WEST', 'name' => 'West warehouse']);
    $this->customer = Contact::factory()->customer()->create();
    $this->item = Item::factory()->tracked()->create([
        'is_active' => true,
        'income_account_id' => Account::where('subtype', AccountSubtype::Income->value)->firstOrFail()->id,
        'inventory_asset_account_id' => Account::where('subtype', AccountSubtype::Inventory->value)->firstOrFail()->id,
        'cogs_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail()->id,
    ]);
    $this->date = today()->toDateString();
    $this->costing = app(InventoryCostingFactory::class)->for($this->company);
    $this->costing->recordReceipt($this->item, '3', 300, MovementContext::for(
        $this->date, warehouseId: $this->branch->id, totalCostCents: 901,
    ));
    $this->balance = StockBalance::where('warehouse_id', $this->branch->id)->where('item_id', $this->item->id)->sole();
    $this->line = [
        'account_id' => $this->item->income_account_id, 'item_id' => $this->item->id,
        'warehouse_id' => $this->branch->id, 'quantity' => '3', 'unit_price_cents' => 1000,
    ];
    $this->data = ['contact_id' => $this->customer->id, 'lines' => [$this->line]];
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('keeps the reservation through draft edits and releases only the posted quantity or cancelled remainder', function () {
    $order = app(SaveSalesOrder::class)->handle($this->data + ['order_date' => $this->date]);
    $source = $order->lines->sole();
    $draft = app(FulfillSalesOrder::class)->handle($order, [$source->id => 2]);
    expect($draft->lines->sole()->warehouse_id)->toBe($this->branch->id);

    $draft = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => $this->date,
        'lines' => [['quantity' => '2'] + $this->line],
    ], $draft);
    expect($draft->lines->sole()->sales_order_line_id)->toBe($source->id)
        ->and((float) $this->balance->refresh()->reserved)->toBe(3.0)
        ->and((float) $this->balance->on_hand)->toBe(3.0)
        ->and(StockMovement::count())->toBe(1);

    $other = app(SaveInvoice::class)->handle($this->data + ['invoice_date' => $this->date]);
    expect(fn () => app(InvoicePoster::class)->post($other))->toThrow(InsufficientStockException::class);
    app(InvoicePoster::class)->post($draft);
    expect((float) $this->balance->refresh()->reserved)->toBe(1.0)
        ->and((float) $this->balance->on_hand)->toBe(1.0);

    $order->update(['status' => SalesOrderStatus::Cancelled]);
    expect((float) $this->balance->refresh()->reserved)->toBe(0.0)
        ->and((float) $source->refresh()->reserved_quantity)->toBe(0.0);
    app(InvoicePoster::class)->void($draft);
    expect((float) $this->balance->refresh()->on_hand)->toBe(3.0)
        ->and((float) $this->balance->reserved)->toBe(0.0);
});

it('rolls back a partial reservation release if posting fails and frees it on cancel', function () {
    $order = app(SaveSalesOrder::class)->handle([
        'order_date' => $this->date, 'lines' => [['quantity' => '5'] + $this->line],
    ] + $this->data);
    $draft = app(FulfillSalesOrder::class)->handle($order, [$order->lines->sole()->id => 4]);
    expect(fn () => app(InvoicePoster::class)->post($draft))->toThrow(InsufficientStockException::class);
    expect((float) $this->balance->refresh()->reserved)->toBe(3.0)
        ->and((float) $order->lines()->sole()->reserved_quantity)->toBe(3.0);
    $order->update(['status' => SalesOrderStatus::Cancelled]);
    expect((float) $this->balance->refresh()->reserved)->toBe(0.0);
    expect(fn () => app(InvoicePoster::class)->post($draft))->toThrow(PostingValidationException::class);
});

it('moves reservations on order edit and frees them on delete', function () {
    $save = app(SaveSalesOrder::class);
    $order = $save->handle($this->data + ['order_date' => $this->date]);
    $order = $save->handle([
        'order_date' => $this->date, 'lines' => [['quantity' => '1.5'] + $this->line],
    ] + $this->data, $order);
    expect((float) $this->balance->refresh()->reserved)->toBe(1.5);
    $order->delete();
    expect((float) $this->balance->refresh()->reserved)->toBe(0.0);
});

it('checks the receipt warehouse independently and voids back to that warehouse', function () {
    $data = $this->data + [
        'receipt_date' => $this->date,
        'deposit_to_account_id' => Account::where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail()->id,
    ];
    $receipt = app(SaveSalesReceipt::class)->handle(['lines' => [['warehouse_id' => $this->main->id] + $this->line]] + $data);
    $poster = app(SalesReceiptPoster::class);
    expect(fn () => $poster->post($receipt))->toThrow(InsufficientStockException::class);
    $receipt = app(SaveSalesReceipt::class)->handle($data, $receipt);
    expect((float) $this->balance->refresh()->on_hand)->toBe(3.0);
    $poster->post($receipt);
    expect((float) $this->balance->refresh()->on_hand)->toBe(0.0);
    $poster->void($receipt);
    expect((float) $this->balance->refresh()->on_hand)->toBe(3.0);
});

it('returns exact original issue cents, ignores financial credits and excludes voided returns from the cap', function () {
    $invoice = app(SaveInvoice::class)->handle($this->data + ['invoice_date' => $this->date]);
    app(InvoicePoster::class)->post($invoice);
    $this->costing->recordReceipt($this->item, '1', 999, MovementContext::for($this->date, warehouseId: $this->branch->id));

    $memo = fn (string $qty, bool $physical = true) => app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'source_invoice_id' => $invoice->id, 'credit_memo_date' => $this->date,
        'lines' => [[
            'source_invoice_line_id' => $invoice->lines->sole()->id, 'quantity' => $qty, 'return_to_stock' => $physical,
        ] + $this->line],
    ]);
    $post = app(CreditMemoPoster::class);
    $post->post($memo('3', false));
    expect((float) $this->balance->refresh()->on_hand)->toBe(1.0);
    $first = $memo('1');
    $post->post($first);
    expect((int) $this->balance->refresh()->value_cents)->toBe(1299);
    expect(fn () => $post->post($memo('2.0001')))->toThrow(PostingValidationException::class);
    expect(fn () => app(InvoicePoster::class)->void($invoice))->toThrow(PostingValidationException::class);
    $post->void($first);
    $post->post($memo('2'));
    $post->post($memo('1'));
    expect((int) $this->balance->refresh()->value_cents)->toBe(1900)
        ->and((float) $this->balance->on_hand)->toBe(4.0);
});

it('scans a pack as base units without moving stock', function (string $page) {
    $unit = ItemUnit::create(['item_id' => $this->item->id, 'name' => 'Carton', 'factor' => '10']);
    ItemBarcode::create(['item_id' => $this->item->id, 'item_unit_id' => $unit->id, 'code' => '00123', 'type' => 'code128']);
    Livewire::test($page, ['company' => $this->company])
        ->set('barcode', '00123')->call('scanBarcode')
        ->assertSet('lines.0.item_id', $this->item->id)->assertSet('lines.0.quantity', '10')
        ->set('lines.0.warehouse_id', $this->branch->id)
        ->assertSee(__('sales_stock.available', ['qty' => '3']))
        ->set('barcode', 'unknown')->call('scanBarcode')->assertHasErrors('barcode')
        ->assertCount('lines', 1);
    expect(StockMovement::count())->toBe(1);
})->with(['pages::invoices.form', 'pages::sales-receipts.form']);
