<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\PosSessionStatus;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Models\PosRegister;
use App\Models\PosSession;
use App\Models\SalesReceipt;
use App\Models\StockBalance;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Pos\PosAccounts;
use App\Services\Pos\PosDevices;
use App\Services\Pos\PosSync;
use App\Services\Tax\SaudiVatReturnCalculator;
use App\Services\Zatca\TlvQrEncoder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::SaudiArabia)->create(['costing_method' => 'weighted_average', 'features_pos' => true]);
    $this->company->forceFill(['tax_number' => '300000000000003'])->save();
    app()->instance('current_company', $this->company);
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    $this->vat = TaxCode::where('code', 'VAT')->firstOrFail();
    $this->main = WarehouseAccess::main($this->company->id);
    $this->item = Item::factory()->tracked()->create([
        'name' => 'Latte',
        'is_active' => true,
        'default_price_cents' => 1150,
        'default_tax_code_id' => $this->vat->id,
        'income_account_id' => Account::where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail()->id,
        'inventory_asset_account_id' => Account::where('subtype', AccountSubtype::Inventory->value)->firstOrFail()->id,
        'cogs_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail()->id,
    ]);
    $this->stock = fn (string $quantity, int $cost) => app(InventoryCostingFactory::class)->for($this->company)
        ->recordReceipt($this->item, $quantity, intdiv($cost, (int) $quantity), MovementContext::for(
            today()->toDateString(), warehouseId: $this->main->id, totalCostCents: $cost,
        ));
    ($this->stock)('10', 5000);

    $this->cash = PaymentMethod::where('kind', 'cash')->firstOrFail();
    $this->mada = PaymentMethod::where('name', 'mada')->firstOrFail();
    $this->mada->forceFill(['kind' => 'card', 'account_id' => PosAccounts::cardClearing($this->company)])->save();

    $this->register = PosRegister::create([
        'company_id' => $this->company->id,
        'name' => 'Front counter',
        'code' => 'R01',
        'warehouse_id' => $this->main->id,
        'cash_account_id' => PosAccounts::drawer($this->company, 'R01', 'Front counter'),
        'prices_include_tax' => true,
    ]);
    $this->token = PosDevices::pair($this->register, 'Test tablet');
    $this->sessionId = (string) Str::uuid();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function posSync(array $events, ?string $token = null)
{
    return test()->withHeader(PosDevices::HEADER, $token ?? test()->token)
        ->postJson(route('pos.api.sync', test()->company), ['events' => $events]);
}

function posOpen(int $float = 10000): array
{
    return ['id' => test()->sessionId, 'type' => 'session_open', 'at' => now()->toIso8601String(), 'float_cents' => $float];
}

/** Two lattes at 11.50 VAT-inclusive: 20.00 net + 3.00 VAT. */
function posSale(int $sequence, array $payments, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'type' => 'sale',
        'session_id' => test()->sessionId,
        'sequence' => $sequence,
        'issued_at' => now()->toIso8601String(),
        'prices_include_tax' => true,
        'lines' => [['item_id' => test()->item->id, 'quantity' => '2', 'unit_price_cents' => 1150, 'discount_cents' => 0, 'tax_code_id' => test()->vat->id]],
        'payments' => $payments,
        'totals' => ['total_cents' => 2300, 'tax_cents' => 300],
    ], $overrides);
}

function posBalance(int $accountId): int
{
    return (int) DB::table('journal_lines')->where('account_id', $accountId)->where('is_posted', true)->sum(DB::raw('debit_cents - credit_cents'));
}

function posOnHand(): string
{
    return (string) StockBalance::where('warehouse_id', test()->main->id)->where('item_id', test()->item->id)->value('on_hand');
}

it('posts a split-tender, VAT-inclusive sale from the register', function () {
    $sale = posSale(1, [
        ['method_id' => $this->cash->id, 'amount_cents' => 1300, 'tendered_cents' => 1500],
        ['method_id' => $this->mada->id, 'amount_cents' => 1000, 'reference' => 'RRN-1'],
    ]);

    $response = posSync([posOpen(), $sale])->assertOk();

    expect($response->json('results.0.status'))->toBe('ok')
        ->and($response->json('results.1.status'))->toBe('ok')
        ->and($response->json('results.1.number'))->toBe('R01-000001')
        ->and($response->json('last_sequence'))->toBe(1);

    $receipt = SalesReceipt::with('payments')->sole();
    expect($receipt->status)->toBe(SalesReceiptStatus::Posted)
        ->and($receipt->subtotal_cents)->toBe(2000)
        ->and($receipt->tax_cents)->toBe(300)
        ->and($receipt->total_cents)->toBe(2300)
        ->and($receipt->change_cents)->toBe(200)
        ->and($receipt->payments)->toHaveCount(2);

    expect(posBalance($this->register->cash_account_id))->toBe(1300)
        ->and(posBalance($this->mada->account_id))->toBe(1000)
        ->and(posBalance($this->item->income_account_id))->toBe(-2000)
        ->and(posBalance($this->item->cogs_account_id))->toBe(1000)
        ->and(posOnHand())->toStartWith('8');

    $tags = app(TlvQrEncoder::class)->decode($receipt->zatca_qr);
    expect($tags[2])->toBe('300000000000003')
        ->and($tags[4])->toBe('23.00')
        ->and($tags[5])->toBe('3.00');
});

it('is idempotent when the device resends the same events', function () {
    $sale = posSale(1, [['method_id' => $this->cash->id, 'amount_cents' => 2300]]);

    posSync([posOpen(), $sale])->assertOk();
    $again = posSync([posOpen(), $sale])->assertOk();

    expect($again->json('results.1.status'))->toBe('ok')
        ->and(SalesReceipt::count())->toBe(1)
        ->and(PosSession::count())->toBe(1)
        ->and(JournalEntry::where('source_type', SalesReceipt::class)->count())->toBe(1);
});

it('refunds part of a sale at its original cost and nets it off the VAT return', function () {
    $sale = posSale(1, [['method_id' => $this->cash->id, 'amount_cents' => 2300]]);
    posSync([posOpen(), $sale])->assertOk();

    $refund = [
        'id' => (string) Str::uuid(),
        'type' => 'refund',
        'session_id' => $this->sessionId,
        'sequence' => 2,
        'refund_of' => $sale['id'],
        'issued_at' => now()->toIso8601String(),
        'lines' => [['line_order' => 0, 'quantity' => '1']],
        'payments' => [['method_id' => $this->cash->id, 'amount_cents' => 1150]],
        'totals' => ['total_cents' => 1150, 'tax_cents' => 150],
    ];
    expect(posSync([$refund])->assertOk()->json('results.0.status'))->toBe('ok');

    $credit = SalesReceipt::where('kind', SalesReceipt::KIND_REFUND)->sole();
    expect($credit->status)->toBe(SalesReceiptStatus::Posted)
        ->and($credit->refund_of_sales_receipt_id)->toBe(SalesReceipt::where('kind', 'sale')->value('id'))
        ->and(posBalance($this->register->cash_account_id))->toBe(1150)
        ->and(posBalance($this->item->income_account_id))->toBe(-1000)
        ->and(posBalance($this->item->cogs_account_id))->toBe(500)
        ->and(posOnHand())->toStartWith('9');

    $vat = app(SaudiVatReturnCalculator::class)->forPeriod($this->company, CarbonImmutable::today()->startOfMonth(), CarbonImmutable::today()->endOfMonth());
    expect($vat['standard_sales_cents'])->toBe(1000)
        ->and($vat['standard_sales_vat_cents'])->toBe(150);

    // Only one latte is left to refund on that sale.
    $tooMany = array_merge($refund, ['id' => (string) Str::uuid(), 'sequence' => 3, 'lines' => [['line_order' => 0, 'quantity' => '2']], 'payments' => [['method_id' => $this->cash->id, 'amount_cents' => 2300]], 'totals' => ['total_cents' => 2300, 'tax_cents' => 300]]);
    $result = posSync([$tooMany])->json('results.0');
    expect($result['status'])->toBe('pending')
        ->and($result['message'])->toBe(__('pos.errors.refund_quantity'));
});

it('keeps an oversold receipt as a draft that blocks closing until it is posted again', function () {
    $sale = posSale(1, [['method_id' => $this->cash->id, 'amount_cents' => 13800]], [
        'lines' => [['item_id' => $this->item->id, 'quantity' => '12', 'unit_price_cents' => 1150, 'discount_cents' => 0, 'tax_code_id' => $this->vat->id]],
        'totals' => ['total_cents' => 13800, 'tax_cents' => 1800],
    ]);

    $result = posSync([posOpen(), $sale])->json('results.1');
    expect($result['status'])->toBe('pending')
        ->and($result['message'])->not->toBeEmpty();

    $receipt = SalesReceipt::sole();
    expect($receipt->status)->toBe(SalesReceiptStatus::Draft)
        ->and($receipt->sales_receipt_no)->toBe('R01-000001');

    $close = ['id' => $this->sessionId, 'type' => 'session_close', 'at' => now()->toIso8601String(), 'counted_cents' => 23800];
    expect(posSync([$close])->json('results.0.status'))->toBe('error')
        ->and(PosSession::sole()->status)->toBe(PosSessionStatus::Open);

    ($this->stock)('5', 2500);
    $posted = app(PosSync::class)->retry($receipt);
    expect($posted->status)->toBe(SalesReceiptStatus::Posted)
        ->and($posted->pos_sync_error)->toBeNull();

    expect(posSync([$close])->json('results.0.status'))->toBe('ok');
});

it('closes a shift with a shortage and hands cash to the bank', function () {
    $bank = Account::where('subtype', AccountSubtype::Bank->value)->where('is_system', false)->orderBy('code')->firstOrFail();
    $sale = posSale(1, [['method_id' => $this->cash->id, 'amount_cents' => 2300]]);
    $close = [
        'id' => $this->sessionId, 'type' => 'session_close', 'at' => now()->toIso8601String(),
        // Float 100.00 + sale 23.00 = 123.00 expected; 122.00 counted, 100.00 banked.
        'counted_cents' => 12200, 'transfer_cents' => 10000, 'transfer_account_id' => $bank->id,
    ];

    $report = posSync([posOpen(10000), $sale, $close])->assertOk()->json('results.2.report');

    $session = PosSession::sole();
    expect($session->status)->toBe(PosSessionStatus::Closed)
        ->and($session->expected_cash_cents)->toBe(12300)
        ->and($session->difference_cents)->toBe(-100)
        ->and($report['net_cents'])->toBe(2300);

    // The unfunded float came into the books at close; the drawer keeps what stayed in it.
    expect(posBalance($this->register->cash_account_id))->toBe(2200)
        ->and(posBalance($bank->id))->toBe(10000)
        ->and(posBalance(PosAccounts::overShort($this->company)))->toBe(-9900);
});

it('posts drawer movements against the chosen account', function () {
    $expense = Account::where('type', 'expense')->orderBy('code')->firstOrFail();
    $move = ['id' => (string) Str::uuid(), 'type' => 'cash', 'session_id' => $this->sessionId, 'direction' => 'out', 'amount_cents' => 500, 'account_id' => $expense->id, 'reason' => 'Milk', 'at' => now()->toIso8601String()];

    expect(posSync([posOpen(), $move, $move])->json('results.2.status'))->toBe('ok');

    expect(posBalance($this->register->cash_account_id))->toBe(-500)
        ->and(posBalance($expense->id))->toBe(500);
});

it('rejects a device that is not paired, and a revoked one', function () {
    posSync([posOpen()], str_repeat('x', 48))->assertStatus(428);

    $old = $this->token;
    PosDevices::pair($this->register, 'New tablet');
    posSync([posOpen()], $old)->assertStatus(428);

    $this->withHeader(PosDevices::HEADER, $old)->getJson(route('pos.api.bootstrap', $this->company))->assertStatus(428);
});

it('never lets a paired device sell into another company', function () {
    $other = Company::factory()->forCountry(Country::SaudiArabia)->create();
    $other->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);

    $this->withHeader(PosDevices::HEADER, $this->token)
        ->postJson(route('pos.api.sync', $other), ['events' => [posOpen()]])
        ->assertStatus(428);
});

it('keeps cashiers without sales access out', function () {
    $viewer = customSectionsMember($this->company, []);
    $this->actingAs($viewer);

    posSync([posOpen()])->assertForbidden();
    $this->get(route('pos.registers.index', $this->company))->assertForbidden();
});

it('protects a posted receipt and its payments from changes', function () {
    posSync([posOpen(), posSale(1, [['method_id' => $this->cash->id, 'amount_cents' => 2300]])])->assertOk();
    $payment = SalesReceipt::sole()->payments()->sole();

    expect(fn () => DB::table('sales_receipt_payments')->where('id', $payment->id)->update(['amount_cents' => 1]))
        ->toThrow(Illuminate\Database\QueryException::class);
    expect(fn () => DB::table('sales_receipts')->where('id', $payment->sales_receipt_id)->update(['total_cents' => 1]))
        ->toThrow(Illuminate\Database\QueryException::class);
});

it('serves the catalog with prices, stock and the manager PIN hash for offline use', function () {
    $this->register->setManagerPin('4321');
    $this->register->save();

    $boot = $this->withHeader(PosDevices::HEADER, $this->token)->getJson(route('pos.api.bootstrap', $this->company))->assertOk();

    $item = collect($boot->json('items'))->firstWhere('id', $this->item->id);
    $pin = $boot->json('register.manager_pin');
    expect($item['price_cents'])->toBe(1150)
        ->and((float) $item['available'])->toBe(10.0)
        ->and(collect($boot->json('payment_methods'))->pluck('kind')->all())->toContain('cash', 'card')
        ->and(PosRegister::hashPin('4321', $pin['salt']))->toBe($pin['hash'])
        ->and($pin['iterations'])->toBe(PosRegister::PIN_ITERATIONS);
});
