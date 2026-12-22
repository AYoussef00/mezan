<?php

use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SavePurchaseOrder;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemUnit;
use App\Models\StockMovement;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Posting\BillPoster;
use App\Services\Posting\VendorCreditPoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average']);
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
    $this->main = WarehouseAccess::main($this->company->id);
    $this->east = Warehouse::create(['code' => 'EAST', 'name' => 'East store']);
    $this->vendor = Contact::create(['display_name' => 'Widget supply', 'is_vendor' => true]);
    $this->asset = Account::where('subtype', AccountSubtype::Inventory->value)->firstOrFail();
    $this->expense = Account::where('subtype', AccountSubtype::Expense->value)->firstOrFail();
    $this->item = Item::factory()->tracked()->create([
        'inventory_asset_account_id' => $this->asset->id,
        'expense_account_id' => $this->expense->id,
        'cogs_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold->value)->value('id'),
    ]);
    $this->line = [
        'item_id' => $this->item->id, 'account_id' => $this->expense->id, 'warehouse_id' => $this->east->id,
        'quantity' => '6', 'unit_price_cents' => 100,
    ];
    $this->billData = ['contact_id' => $this->vendor->id, 'bill_date' => today()->toDateString()];
    $this->creditData = ['contact_id' => $this->vendor->id, 'vendor_credit_date' => today()->toDateString()];
    $this->balance = fn (Warehouse $warehouse) => DB::table('stock_balances')
        ->where('company_id', $this->company->id)->where('warehouse_id', $warehouse->id)
        ->where('item_id', $this->item->id)->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('keeps the PO line, warehouse and outstanding quantity through a partial draft edit and reversal', function () {
    $order = app(SavePurchaseOrder::class)->handle([
        'contact_id' => $this->vendor->id, 'po_date' => today()->toDateString(), 'lines' => [$this->line],
    ]);
    $source = $order->lines->sole();
    $bill = app(FulfillPurchaseOrder::class)->handle($order, [$source->id => '2.5']);
    expect($bill->lines->sole()->warehouse_id)->toBe($this->east->id)
        ->and(StockMovement::count())->toBe(0);

    $edited = ['quantity' => '3'] + $this->line;
    unset($edited['warehouse_id']);
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [$edited]], $bill);
    expect($bill->lines->sole()->purchase_order_line_id)->toBe($source->id)
        ->and($bill->lines->sole()->warehouse_id)->toBe($this->east->id)
        ->and($source->fresh()->qtyBackordered())->toBe(3.0);

    expect(fn () => app(FulfillPurchaseOrder::class)->handle($order, [$source->id => '3.0001']))
        ->toThrow(RuntimeException::class);
    expect(fn () => app(SaveBill::class)->handle($this->billData + [
        'lines' => [['warehouse_id' => $this->main->id] + $edited],
    ], $bill))->toThrow(ValidationException::class);

    app(BillPoster::class)->post($bill->fresh());
    expect((float) ($this->balance)($this->east)->on_hand)->toBe(3.0)
        ->and((float) (($this->balance)($this->main)->on_hand ?? 0))->toBe(0.0);
    app(BillPoster::class)->void($bill->fresh());
    expect((float) ($this->balance)($this->east)->on_hand)->toBe(0.0)
        ->and($source->fresh()->qtyBackordered())->toBe(6.0);
});

it('carries nonrecoverable tax exactly instead of multiplying the rounded unit cost', function () {
    $tax = TaxCode::create(['code' => 'NR', 'name' => 'Duty', 'rate_basis_points' => 100, 'is_recoverable' => false]);
    $bill = app(SaveBill::class)->handle($this->billData + [
        'lines' => [['tax_code_id' => $tax->id, 'tax_override_cents' => 1] + $this->line],
    ]);
    app(BillPoster::class)->post($bill);
    expect((int) ($this->balance)($this->east)->value_cents)->toBe(601)
        ->and((int) StockMovement::sole()->total_cost_cents)->toBe(601)
        ->and((int) $this->asset->fresh()->balance_cents)->toBe(601);
});

it('keeps financial credits out of stock and enforces source limits when two drafts compete', function () {
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [$this->line]]);
    app(BillPoster::class)->post($bill);
    $source = ['source_bill_line_id' => $bill->lines->sole()->id] + $this->line;
    $save = fn (array $line) => app(SaveVendorCredit::class)->handle($this->creditData + ['lines' => [$line]]);
    $poster = app(VendorCreditPoster::class);
    $financial = $save(['returns_stock' => false] + $source);
    $poster->post($financial);
    expect(StockMovement::count())->toBe(1)
        ->and($financial->lines->sole()->warehouse_id)->toBeNull()
        ->and((int) $this->asset->fresh()->balance_cents)->toBe(600);

    expect(fn () => $save(['warehouse_id' => $this->main->id] + $source))->toThrow(ValidationException::class);
    $first = $save(['quantity' => '4'] + $source);
    $second = $save(['quantity' => '3'] + $source);
    $poster->post($first);
    expect((float) ($this->balance)($this->east)->on_hand)->toBe(2.0);
    expect(fn () => $poster->post($second))->toThrow(PostingValidationException::class);
    expect(fn () => app(BillPoster::class)->void($bill->fresh()))->toThrow(PostingValidationException::class);
    $poster->void($first->fresh());
    $poster->post($second->fresh());
    expect((float) ($this->balance)($this->east)->on_hand)->toBe(3.0);
});

it('cannot issue a return against stock in a different warehouse', function () {
    $bill = app(SaveBill::class)->handle($this->billData + ['lines' => [$this->line]]);
    app(BillPoster::class)->post($bill);
    $credit = app(SaveVendorCredit::class)->handle($this->creditData + [
        'lines' => [['warehouse_id' => $this->main->id] + $this->line],
    ]);
    expect(fn () => app(VendorCreditPoster::class)->post($credit))->toThrow(InsufficientStockException::class);
    expect($credit->fresh()->journal_entry_id)->toBeNull()
        ->and((float) ($this->balance)($this->east)->on_hand)->toBe(6.0);
});

it('rejects a warehouse from another company', function () {
    app()->forgetInstance('current_company');
    $other = WarehouseAccess::main(Company::factory()->create()->id);
    app()->instance('current_company', $this->company);
    expect(fn () => app(SaveBill::class)->handle($this->billData + [
        'lines' => [['warehouse_id' => $other->id] + $this->line],
    ]))->toThrow(AuthorizationException::class);
});

it('round trips the authorized warehouse through API drafts and posting', function () {
    $key = CompanyApiKey::mint($this->company, 'Purchases', $this->user->id);
    $headers = ['Authorization' => 'Bearer '.$key['plaintext']];
    $data = $this->billData + ['lines' => [$this->line]];
    $this->app['auth']->forgetGuards();
    app()->forgetInstance('current_company');
    $id = $this->postJson('/api/v1/bills', ['post' => false] + $data, $headers)
        ->assertCreated()->assertJsonPath('data.lines.0.warehouse_id', $this->east->id)->json('data.id');
    $this->patchJson("/api/v1/bills/$id", $data, $headers)
        ->assertOk()->assertJsonPath('data.lines.0.warehouse_id', $this->east->id);
    $this->postJson("/api/v1/bills/$id/post", [], $headers)
        ->assertOk()->assertJsonPath('data.lines.0.warehouse_id', $this->east->id);
});

it('scans units into base quantities and rejects unknown codes without changing the line', function (string $form) {
    $unit = ItemUnit::create([
        'company_id' => $this->company->id, 'item_id' => $this->item->id, 'name' => 'Pack', 'factor' => '10.0000',
    ]);
    ItemBarcode::create([
        'company_id' => $this->company->id, 'item_id' => $this->item->id, 'item_unit_id' => $unit->id,
        'code' => '0012345678', 'type' => 'code128', 'is_active' => true,
    ]);
    Livewire::test($form, ['company' => $this->company])
        ->set('barcode', '0012345678')->call('scanBarcode')
        ->assertSet('lines.0.item_id', $this->item->id)->assertSet('lines.0.quantity', '10')
        ->set('lines.0.warehouse_id', $this->east->id)
        ->set('barcode', '0012345678')->call('scanBarcode')->assertSet('lines.0.quantity', '20')
        ->assertSet('lines.0.warehouse_id', $this->east->id)
        ->set('barcode', 'UNKNOWN')->call('scanBarcode')->assertHasErrors('barcode')
        ->assertSet('lines.0.quantity', '20');
})->with(['pages::bills.form', 'pages::purchase-orders.form', 'pages::vendor-credits.form']);
