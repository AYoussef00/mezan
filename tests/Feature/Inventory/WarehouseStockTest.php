<?php

use App\Actions\Inventory\SaveItemCodes;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\StockAdjustmentAccess;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Inventory\WarehouseStock;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true]);
    app()->instance('current_company', $this->company);
    $this->main = WarehouseAccess::main($this->company->id);
    $this->second = Warehouse::create(['code' => 'JED', 'name' => 'Jeddah']);
    $this->item = Item::factory()->tracked()->create();
    $this->context = MovementContext::for('2026-03-10', warehouseId: $this->main->id);
});

afterEach(function () {
    app()->forgetInstance('current_api_key');
    app()->forgetInstance('current_company');
});

it('assigns old movements to MAIN once without rewriting sealed adjustments or creating journals', function (string $method) {
    $this->actingAs(editLockMember($this->company, CompanyRole::Owner));
    $this->company->forceFill(['costing_method' => $method])->save();
    $this->item->forceFill(['qty_on_hand_cached' => '2.5', 'unit_cost_cents_cached' => 101])->save();
    $document = StockAdjustment::create(['adjustment_no' => 'OB-1', 'adjustment_date' => '2026-03-10', 'reason' => 'opening_balance']);
    $line = $document->lines()->create(['item_id' => $this->item->id, 'qty_change' => '2.5', 'unit_cost_cents' => 101, 'line_order' => 0]);
    $document->update(['posted_at' => now()]);
    $movement = StockMovement::create([
        'item_id' => $this->item->id, 'movement_date' => '2026-03-10', 'qty_change' => '2.5',
        'unit_cost_cents' => 101, 'total_cost_cents' => 253, 'source_type' => StockAdjustment::class,
        'source_id' => $document->id, 'source_line_id' => $line->id,
    ]);
    if ($method === 'fifo') {
        StockLayer::create(['item_id' => $this->item->id, 'stock_movement_id' => $movement->id,
            'qty_remaining' => '2.5', 'unit_cost_cents' => 101]);
    }
    $before = DB::table('journal_entries')->count();
    $migration = require database_path('migrations/2026_12_21_020000_add_warehouse_stock_balances.php');
    $migration->backfill();
    $migration->backfill();
    expect(StockBalance::sole()->value_cents)->toBe(253)
        ->and(StockBalance::sole()->on_hand)->toBe('2.5000')
        ->and(StockMovement::sole()->warehouse_id)->toBe($this->main->id)
        ->and(DB::table('stock_adjustment_lines')->find($line->id)->warehouse_id)->toBeNull()
        ->and(StockAdjustmentAccess::visible($this->company)->sole()->lines->sole()->warehouse_id)->toBe($this->main->id)
        ->and(DB::table('journal_entries')->count())->toBe($before);
})->with(['fifo', 'weighted_average']);

it('preserves cents through fractional issues, reservations and a single reversal', function (string $method) {
    $this->company->forceFill(['costing_method' => $method])->save();
    $engine = app(InventoryCostingFactory::class)->for($this->company);
    $receipt = $engine->recordReceipt($this->item, '1.5', 67,
        MovementContext::for('2026-03-10', warehouseId: $this->main->id, totalCostCents: 100));
    $engine->recordReceipt($this->item, '10', 900, MovementContext::for('2026-03-10', warehouseId: $this->second->id));
    DB::transaction(fn () => WarehouseStock::reserve($this->item, $this->main->id, '1'));
    expect(fn () => $engine->recordIssue($this->item, '0.5001', $this->context))->toThrow(InsufficientStockException::class);
    $issue = $engine->recordIssue($this->item, '0.5', $this->context);
    expect($issue['cost_cents'])->toBe(33)
        ->and(fn () => $engine->reverse($receipt))->toThrow(RuntimeException::class);
    $undo = $engine->reverse($issue['movement']);
    expect(fn () => $engine->reverse($issue['movement']))->toThrow(RuntimeException::class)
        ->and(fn () => $engine->reverse($undo))->toThrow(RuntimeException::class)
        ->and(StockBalance::where('warehouse_id', $this->main->id)->sole()->value_cents)->toBe(100);
    DB::transaction(fn () => WarehouseStock::release($this->item, $this->main->id, '1'));
    foreach ([33, 34, 33] as $slice) {
        expect($engine->recordIssue($this->item, '0.5', $this->context)['cost_cents'])->toBe($slice);
    }
    expect(StockBalance::where('warehouse_id', $this->main->id)->sole()->value_cents)->toBe(0)
        ->and(StockMovement::sum('total_cost_cents'))->toEqual(9000)
        ->and($this->item->fresh()->qty_on_hand_cached)->toBe('10.0000');
})->with(['fifo', 'weighted_average']);

it('limits inventory API results to the key creator’s sites and cost grants', function () {
    $member = customSectionsMember($this->company, [Section::Inventory]);
    WarehouseMember::create(['user_id' => $member->id, 'warehouse_id' => $this->main->id, 'can_view' => true]);
    $owner = editLockMember($this->company, CompanyRole::Owner);
    $headers = fn ($actor) => ['Authorization' => 'Bearer '.CompanyApiKey::mint(
        $this->company, 'Inventory', $actor->id, ['inventory:read'],
    )['plaintext']];
    $limited = $headers($member);
    $full = $headers($owner);
    app(SaveItemCodes::class)->handle($this->item, ['barcode' => '0000123']);
    app(InventoryCostingFactory::class)->for($this->company)->recordReceipt($this->item, '3', 450, $this->context);
    $this->getJson('/api/v1/warehouses', $limited)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.can_cost', false);
    $this->getJson('/api/v1/inventory/balances?search=0000123', $limited)->assertOk()
        ->assertJsonPath('data.0.available', '3.0000')->assertJsonMissingPath('data.0.value_cents');
    $this->getJson('/api/v1/inventory/movements', $limited)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonMissingPath('data.0.total_cost_cents');
    $this->postJson('/api/v1/inventory/barcodes/resolve', ['code' => '0000123'], $limited)
        ->assertOk()->assertJsonPath('data.item_id', $this->item->id);
    $this->getJson('/api/v1/inventory/balances?warehouse_id='.$this->second->id, $limited)->assertForbidden();
    $this->getJson('/api/v1/inventory/balances?warehouse_id='.$this->main->id, $full)->assertOk()
        ->assertJsonPath('data.0.value_cents', 1350);
});
