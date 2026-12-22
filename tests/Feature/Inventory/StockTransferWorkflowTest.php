<?php

use App\Actions\Inventory\ProcessStockTransfer;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StockShipmentAllocation;
use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\OpeningStock;
use App\Services\Inventory\StockTransferLedger;
use App\Services\Inventory\StockTransit;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true, 'costing_method' => 'weighted_average']);
    $this->owner = editLockMember($this->company, CompanyRole::Owner);
    $this->actingAs($this->owner);
    app()->instance('current_company', $this->company);
    $this->origin = WarehouseAccess::main($this->company->id);
    $this->destination = Warehouse::create(['code' => 'WEST', 'name' => 'West']);
    $this->item = Item::factory()->tracked()->create([
        'sku' => 'WT-TEST',
        'inventory_asset_account_id' => Account::where('subtype', AccountSubtype::Inventory)->firstOrFail()->id,
        'cogs_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold)->firstOrFail()->id,
    ]);
    $this->date = $this->company->currentDateTime()->subDays(3)->toDateString();
    $this->draft = [
        'from_warehouse_id' => $this->origin->id,
        'to_warehouse_id' => $this->destination->id,
        'transfer_date' => $this->date,
        'lines' => [['item_id' => $this->item->id, 'quantity' => '8']],
    ];
});

afterEach(function () {
    app()->forgetInstance('current_api_key');
    app()->forgetInstance('current_company');
});

function seedTransferStock(string $qty = '10', int $unit = 125, ?int $total = null): void
{
    app(InventoryCostingFactory::class)->for(test()->company)->recordReceipt(
        test()->item, $qty, $unit, MovementContext::for(test()->date, warehouseId: test()->origin->id, totalCostCents: $total),
    );
}

function runTransfer(string $action, ?StockTransfer $transfer = null, array $payload = [], ?string $key = null): StockTransfer
{
    return app(ProcessStockTransfer::class)->handle(
        test()->company, $action, $action === 'create' ? $payload + test()->draft : $payload,
        $key ?? (string) Str::uuid(), $transfer?->id,
    );
}

function transferQuantity(string $qty, ?int $shipment = null): array
{
    $payload = ['lines' => [['item_id' => test()->item->id, 'quantity' => $qty]]];

    return $shipment === null ? $payload : $payload + ['shipment_id' => $shipment];
}

it('edits only drafts, reserves once and rejects stale or conflicting requests', function () {
    seedTransferStock();
    $transfer = runTransfer('create', key: 'draft');
    expect(runTransfer('create', key: 'draft')->id)->toBe($transfer->id)
        ->and(fn () => runTransfer('create', payload: transferQuantity('1'), key: 'draft'))->toThrow(ValidationException::class);
    $data = ['version' => 1] + transferQuantity('6') + $this->draft;
    $transfer = runTransfer('update', $transfer, $data);
    expect(fn () => runTransfer('update', $transfer, $data))->toThrow(ValidationException::class);
    runTransfer('approve', $transfer, key: 'approve');
    runTransfer('approve', $transfer, key: 'approve');
    expect($transfer->fresh()->status)->toBe('approved')
        ->and(StockBalance::where('warehouse_id', $this->origin->id)->sole()->reserved)->toBe('6.0000')
        ->and(fn () => runTransfer('update', $transfer, ['version' => 3] + $data))->toThrow(ValidationException::class)
        ->and(fn () => runTransfer('ship', $transfer, transferQuantity('6.0001')))->toThrow(ValidationException::class)
        ->and(StockTransferEvent::count())->toBe(3)
        ->and(StockMovement::count())->toBe(1);
});

it('posts partial shipments to transit, prevents cross-shipment overreceipt and releases only unshipped stock', function () {
    seedTransferStock();
    $transfer = runTransfer('approve', runTransfer('create'));
    $another = runTransfer('approve', runTransfer('create', payload: transferQuantity('2')));
    $ship = transferQuantity('3') + ['event_date' => $this->date];
    runTransfer('ship', $transfer, $ship, 'ship-1');
    runTransfer('ship', $transfer, $ship, 'ship-1');
    $shipment = $transfer->events()->where('action', 'ship')->sole();
    $transit = Account::where('code', StockTransferLedger::TRANSIT_CODE)->sole();
    $entry = JournalEntry::findOrFail($shipment->journal_entry_id);
    expect($entry->isPosted())->toBeTrue()
        ->and($entry->lines->firstWhere('account_id', $transit->id)->debit_cents)->toBe(375)
        ->and($entry->lines->firstWhere('account_id', $this->item->inventory_asset_account_id)->credit_cents)->toBe(375)
        ->and(StockTransit::query($this->company->id)->sum('remaining_cents'))->toEqual(375);
    runTransfer('ship', $transfer, transferQuantity('2'));
    runTransfer('cancel', $transfer);
    expect($transfer->fresh()->status)->toBe('in_transit')
        ->and($transfer->lines()->sole()->cancelled)->toBe('3.0000')
        ->and(StockBalance::where('warehouse_id', $this->origin->id)->sole()->reserved)->toBe('2.0000');
    runTransfer('receive', $transfer, transferQuantity('2', $shipment->id), 'accept');
    runTransfer('receive', $transfer, transferQuantity('2', $shipment->id), 'accept');
    expect(fn () => runTransfer('receive', $transfer, transferQuantity('1.0001', $shipment->id)))->toThrow(ValidationException::class)
        ->and(StockBalance::where('warehouse_id', $this->destination->id)->sole()->value_cents)->toBe(250)
        ->and(StockTransit::query($this->company->id)->sum('remaining_cents'))->toEqual(375)
        ->and(StockTransit::query($this->company->id, $this->date)->sum('remaining_cents'))->toEqual(375);
    runTransfer('return', $transfer, transferQuantity('1', $shipment->id) + ['notes' => 'Rejected']);
    $second = $transfer->events()->where('action', 'ship')->get()->last();
    runTransfer('shortage', $transfer, transferQuantity('2', $second->id) + ['notes' => 'Lost']);
    $loss = JournalEntry::findOrFail($transfer->events()->where('action', 'shortage')->sole()->journal_entry_id);
    expect($loss->lines->firstWhere('account_id', $this->item->cogs_account_id)->debit_cents)->toBe(250)
        ->and($loss->lines->firstWhere('account_id', $transit->id)->credit_cents)->toBe(250)
        ->and($transfer->fresh()->status)->toBe('closed')
        ->and($another->fresh()->status)->toBe('approved')
        ->and(StockBalance::where('warehouse_id', $this->origin->id)->sole()->on_hand)->toBe('6.0000')
        ->and(StockBalance::sum('value_cents'))->toEqual(1000)
        ->and(StockTransit::query($this->company->id)->count())->toBe(0)
        ->and($transit->fresh()->balance_cents)->toEqual(0)
        ->and(StockShipmentAllocation::count())->toBe(3)
        ->and(StockMovement::where('source_type', StockTransferEvent::class)->whereNull('journal_entry_id')->count())->toBe(0);
});

it('keeps the same company value through partial receipt with different site costs', function (string $method, int $shipped, int $received) {
    $this->company->forceFill(['costing_method' => $method])->save();
    seedTransferStock('4', 1000);
    seedTransferStock('6', 1500);
    app(InventoryCostingFactory::class)->for($this->company)->recordReceipt(
        $this->item, '2', 2000, MovementContext::for($this->date, warehouseId: $this->destination->id),
    );
    $transfer = runTransfer('approve', runTransfer('create', payload: transferQuantity('6')));
    runTransfer('ship', $transfer, transferQuantity('6'));
    $shipment = $transfer->events()->where('action', 'ship')->sole();
    expect(StockTransit::query($this->company->id)->sum('remaining_cents'))->toEqual($shipped);
    runTransfer('receive', $transfer, transferQuantity('4', $shipment->id));

    $inTransit = StockTransit::query($this->company->id);
    expect($inTransit->sum('remaining_qty'))->toEqual(2)
        ->and($inTransit->sum('remaining_cents'))->toEqual($shipped - $received)
        ->and(StockBalance::where('warehouse_id', $this->destination->id)->sole()->value_cents)->toBe(4000 + $received)
        ->and(StockBalance::sum('on_hand') + $inTransit->sum('remaining_qty'))->toEqual(12)
        ->and(StockBalance::sum('value_cents') + $inTransit->sum('remaining_cents'))->toEqual(17000);
})->with([['fifo', 7000, 4000], ['weighted_average', 7800, 5200]]);

it('preserves exact weighted average residuals across three receipts', function () {
    seedTransferStock('3', 33, 100);
    $transfer = runTransfer('approve', runTransfer('create', payload: transferQuantity('3')));
    runTransfer('ship', $transfer, transferQuantity('3'));
    expect(fn () => OpeningStock::assertEmpty($this->item->fresh()))->toThrow(ValidationException::class);
    $shipment = $transfer->events()->where('action', 'ship')->sole();
    foreach ([67, 33, 0] as $remaining) {
        runTransfer('receive', $transfer, transferQuantity('1', $shipment->id));
        expect(StockTransit::query($this->company->id)->sum('remaining_cents'))->toEqual($remaining);
    }
    expect(StockShipmentAllocation::orderBy('id')->pluck('cost_cents')->all())->toBe([33, 34, 33])
        ->and(StockBalance::where('warehouse_id', $this->destination->id)->sole()->value_cents)->toBe(100)
        ->and($transfer->fresh()->status)->toBe('completed');
});

it('retains each FIFO cost layer and bypasses GL only for an atomic same-account move', function (bool $direct) {
    $this->company->forceFill(['costing_method' => 'fifo'])->save();
    seedTransferStock('3', 100);
    seedTransferStock('6', 200);
    $transfer = runTransfer('create');
    if ($direct) {
        runTransfer('direct', $transfer, key: 'direct');
        runTransfer('direct', $transfer, key: 'direct');
    } else {
        runTransfer('approve', $transfer);
        runTransfer('ship', $transfer, transferQuantity('8'));
        $shipment = $transfer->events()->where('action', 'ship')->sole();
        runTransfer('receive', $transfer, transferQuantity('8', $shipment->id));
    }
    expect($transfer->fresh()->status)->toBe('completed')
        ->and(StockMovement::where('warehouse_id', $this->destination->id)->orderBy('id')->pluck('total_cost_cents')->all())->toBe([300, 1000])
        ->and(StockBalance::sum('value_cents'))->toEqual(1500)
        ->and(JournalEntry::where('source_type', StockTransferEvent::class)->count())->toBe($direct ? 0 : 2)
        ->and(StockTransit::query($this->company->id)->exists())->toBeFalse()
        ->and(AccountingAuditLog::where('auditable_type', StockTransfer::class)->where('action', 'transfer.posted')->count())->toBe($direct ? 1 : 2);
})->with([true, false]);

it('enforces period locks even without a journal and rolls back a failed ledger posting', function () {
    seedTransferStock();
    $transfer = runTransfer('create');
    $this->company->forceFill(['lock_date' => $this->date])->save();
    expect(fn () => runTransfer('direct', $transfer, ['event_date' => $this->date]))->toThrow(PeriodLockedException::class);
    runTransfer('approve', $transfer);
    Account::whereKey($this->item->inventory_asset_account_id)->update(['is_active' => false]);
    expect(fn () => runTransfer('ship', $transfer, transferQuantity('8')))->toThrow(ValidationException::class)
        ->and($transfer->fresh()->status)->toBe('approved')
        ->and($transfer->lines()->sole()->reserved)->toBe('8.0000')
        ->and(StockBalance::where('warehouse_id', $this->origin->id)->sole()->reserved)->toBe('8.0000')
        ->and(StockMovement::count())->toBe(1)
        ->and(StockTransferEvent::count())->toBe(2);
});

it('rejects foreign items, foreign warehouses, transit destinations and shipment IDs from other documents', function () {
    seedTransferStock();
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $foreign = Item::factory()->tracked()->create();
    $foreignWarehouse = WarehouseAccess::main($other->id);
    app()->instance('current_company', $this->company);
    expect(fn () => runTransfer('create', payload: ['lines' => [['item_id' => $foreign->id, 'quantity' => 1]]]))->toThrow(ValidationException::class)
        ->and(fn () => runTransfer('create', payload: ['to_warehouse_id' => $foreignWarehouse->id]))->toThrow(AuthorizationException::class)
        ->and(fn () => runTransfer('create', payload: ['to_warehouse_id' => WarehouseAccess::transit($this->company->id)->id]))->toThrow(AuthorizationException::class)
        ->and(StockTransfer::count())->toBe(0);
    $a = runTransfer('approve', runTransfer('create'));
    $b = runTransfer('approve', runTransfer('create', payload: transferQuantity('2')));
    runTransfer('ship', $a, transferQuantity('8'));
    runTransfer('ship', $b, transferQuantity('2'));
    $otherShipment = $b->events()->where('action', 'ship')->sole()->id;
    expect(fn () => runTransfer('receive', $a, transferQuantity('1', $otherShipment)))->toThrow(ValidationException::class)
        ->and(StockShipmentAllocation::count())->toBe(0);
});

it('scopes API reads, mutations, costs and retries to the API key member', function () {
    seedTransferStock();
    $user = editLockMember($this->company, CompanyRole::Admin);
    $headers = fn ($actor, $scope = 'inventory:write') => [
        'Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Transfers', $actor->id, [$scope])['plaintext'],
    ];
    $url = '/api/v1/stock-transfers';
    $owner = $headers($this->owner);
    $reader = $headers($user, 'inventory:read');
    $this->postJson($url, $this->draft, $reader)->assertForbidden();
    $this->postJson($url, $this->draft, $owner)->assertUnprocessable();
    $draft = $owner + ['Idempotency-Key' => 'draft-1'];
    $id = $this->postJson($url, $this->draft, $draft)->assertCreated()->json('data.id');
    $this->postJson($url, $this->draft, $draft)->assertJsonPath('data.id', $id);
    $this->postJson("$url/$id/direct", [], $owner + ['Idempotency-Key' => 'move'])->assertOk()
        ->assertJsonPath('data.events.1.lines.0.cost_cents', 1000);
    WarehouseMember::create(['warehouse_id' => $this->origin->id, 'user_id' => $user->id, 'can_view' => true]);
    $this->getJson("$url/$id", $reader)->assertNotFound();
    WarehouseMember::create(['warehouse_id' => $this->destination->id, 'user_id' => $user->id, 'can_view' => true]);
    $this->getJson("$url/$id", $reader)->assertOk()->assertJsonMissingPath('data.events.1.lines.0.cost_cents');
    $this->postJson($url, $this->draft, $headers($user) + ['Idempotency-Key' => 'denied'])->assertForbidden();
});

it('builds a transfer from repeated SKU scans and displays its history', function () {
    seedTransferStock();
    Livewire::test('pages::inventory.transfers', ['company' => $this->company])
        ->call('open', 'create')->set('barcode', $this->item->sku)->call('scan')
        ->set('barcode', $this->item->sku)->call('scan')->assertSet('lines.0.quantity', '2.0000')
        ->call('save')->assertHasNoErrors()->assertSee('WT-000001')
        ->call('open', 'direct')->call('save')->assertHasNoErrors()->assertSee(__('stock_transfers.events.direct'));
});
