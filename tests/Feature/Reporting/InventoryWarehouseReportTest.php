<?php

use App\Actions\Inventory\ProcessStockTransfer;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Company;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\InventoryReportBuilder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true, 'costing_method' => 'weighted_average']);
    $this->actingAs(editLockMember($this->company, CompanyRole::Owner));
    app()->instance('current_company', $this->company);
    $this->main = WarehouseAccess::main($this->company->id);
    $this->west = Warehouse::create(['code' => 'WEST', 'name' => 'Restricted West']);
    $this->item = Item::factory()->tracked()->create([
        'name' => 'Blue bolt', 'sku' => 'BLUE-42', 'reorder_point' => 2,
        'inventory_asset_account_id' => Account::where('subtype', AccountSubtype::Inventory)->firstOrFail()->id,
    ]);
    $this->reports = app(InventoryReportBuilder::class);
});

afterEach(function () {
    app()->forgetInstance('current_api_key');
    app()->forgetInstance('current_company');
});

function inventoryReportBalance(Warehouse $warehouse, float $qty, int $cents, float $reserved = 0, ?float $point = null): void
{
    DB::table('stock_balances')->insert([
        'company_id' => test()->company->id, 'warehouse_id' => $warehouse->id, 'item_id' => test()->item->id,
        'on_hand' => $qty, 'reserved' => $reserved, 'value_cents' => $cents, 'reorder_point' => $point, 'version' => 1,
    ]);
}

function inventoryReportMovement(Warehouse $warehouse, string $date, float $qty, int $cents, ?int $reversal = null): StockMovement
{
    return StockMovement::create([
        'company_id' => test()->company->id, 'warehouse_id' => $warehouse->id, 'item_id' => test()->item->id,
        'movement_date' => $date, 'qty_change' => $qty, 'unit_cost_cents' => (int) round($cents / $qty),
        'total_cost_cents' => $cents, 'reversal_of_movement_id' => $reversal, 'notes' => 'Movement at '.$warehouse->name,
    ]);
}

it('flags available stock at the warehouse boundary and filters without changing reorder points', function () {
    inventoryReportBalance($this->main, 5.125, 1031, 2, 3.125);
    inventoryReportBalance($this->west, 3, 591);
    $this->item->forceFill(['qty_on_hand_cached' => 999, 'unit_cost_cents_cached' => 999])->save();

    $rows = $this->reports->stockStatus($this->company, search: 'BLUE-42')->keyBy('warehouse_id');
    expect($rows)->toHaveCount(2)
        ->and($rows[$this->main->id])->toMatchArray([
            'qty_on_hand' => 5.125, 'reserved' => 2.0, 'available' => 3.125,
            'reorder_point' => 3.125, 'below_reorder' => true, 'value_cents' => 1031,
        ])
        ->and($rows[$this->west->id]['reorder_point'])->toBe(2.0)
        ->and($this->reports->stockStatus($this->company, lowOnly: true)->sole()['warehouse_id'])->toBe($this->main->id)
        ->and($this->reports->stockStatus($this->company, lowOnly: true, threshold: 3)->sole()['warehouse_id'])->toBe($this->west->id)
        ->and($this->reports->valuationSummary($this->company)['total_value_cents'])->toBe(1622);

    Livewire::test('pages::inventory.index', ['company' => $this->company])
        ->assertOk()->assertSee('Blue bolt')->set('warehouseId', $this->west->id)
        ->set('lowStockOnly', true)->assertDontSee('Blue bolt')
        ->set('threshold', '3')->assertSee('Blue bolt')
        ->set('search', 'missing')->assertDontSee('Blue bolt')
        ->call('clearFilters')->assertSee('Blue bolt');
});

it('sets or clears a warehouse reorder point without changing units or the item default', function () {
    inventoryReportBalance($this->main, 5, 1000);
    $page = Livewire::test('pages::inventory.item-history', ['company' => $this->company, 'item' => $this->item])
        ->set('warehouseId', $this->main->id)->set('reorderPoint', '5.25')
        ->call('saveReorderPoint')->assertHasNoErrors();
    expect($this->reports->stockStatus($this->company, $this->main->id)->sole()['below_reorder'])->toBeTrue();
    $page->set('reorderPoint', '')->call('saveReorderPoint')->assertHasNoErrors();
    expect($this->reports->stockStatus($this->company, $this->main->id)->sole())
        ->toMatchArray(['below_reorder' => false, 'reorder_point' => 2.0, 'qty' => 5.0, 'value_cents' => 1000]);
});

it('replays signed movement cents through the closing date and compares only posted inventory lines', function () {
    inventoryReportBalance($this->main, 99, 99999, 7);
    inventoryReportMovement($this->main, '2026-03-01', 3, 1000);
    $issue = inventoryReportMovement($this->main, '2026-03-02', -1, -333);
    inventoryReportMovement($this->main, '2026-03-03', 1, 333, $issue->id);
    foreach ([['2026-03-02', 669, true], ['2026-03-02', 8800, false], ['2026-03-03', 331, true]] as $i => [$date, $debit, $posted]) {
        $entry = JournalEntry::create(['entry_no' => 'INV-R-'.$i, 'entry_date' => $date, 'is_posted' => false]);
        $entry->lines()->create(['account_id' => $this->item->inventory_asset_account_id, 'debit_cents' => $debit, 'credit_cents' => 0, 'line_order' => 0]);
        $entry->lines()->create(['account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold)->firstOrFail()->id,
            'debit_cents' => 0, 'credit_cents' => $debit, 'line_order' => 1]);
        if ($posted) {
            app(JournalPoster::class)->post($entry);
        }
    }

    $end = $this->reports->valuationSummary($this->company, asOf: '2026-03-02');
    expect($end['rows']->sole())->toMatchArray(['qty' => 2.0, 'value_cents' => 667, 'reserved' => null])
        ->and($end['ledger_cents'])->toBe(669)
        ->and($end['difference_cents'])->toBe(2)
        ->and($this->reports->valuationSummary($this->company, asOf: '2026-03-03')['difference_cents'])->toBe(0)
        ->and($this->reports->valuationSummary($this->company, $this->main->id)['ledger_cents'])->toBeNull()
        ->and($this->reports->valuationSummary($this->company, search: 'Blue')['ledger_cents'])->toBeNull();

    Livewire::test('pages::reports.inventory-valuation', ['company' => $this->company])
        ->set('asOf', '2026-03-02')->assertSee('6.67')->assertSee('0.02')
        ->set('warehouseId', $this->main->id)->assertDontSee('inventory-reconciliation', false);
    Livewire::test('pages::inventory.item-history', ['company' => $this->company, 'item' => $this->item])
        ->set('direction', 'reversal')->assertSee('3.33')
        ->set('asOf', '2026-03-02')->assertSee(__('inventory_reports.no_movements'));
});

it('does not infer hidden stock from the item cache, expose ungranted costs or accept a forged filter', function () {
    inventoryReportBalance($this->west, 111, 654321);
    inventoryReportMovement($this->west, '2026-01-01', 111, 654321);
    inventoryReportMovement($this->main, '2026-01-01', 1, 54321);
    $this->item->update(['qty_on_hand_cached' => 111, 'unit_cost_cents_cached' => 654321]);
    $member = customSectionsMember($this->company, [Section::Inventory, Section::Reports]);
    WarehouseMember::create([
        'user_id' => $member->id, 'warehouse_id' => $this->main->id, 'can_view' => true, 'can_cost' => false,
    ]);
    $this->actingAs($member);

    $report = $this->reports->valuationSummary($this->company);
    expect($report['rows']->sole())->toMatchArray(['qty' => 0.0, 'value_cents' => null, 'can_cost' => false, 'unit_cost_cents' => 0])
        ->and($report['ledger_cents'])->toBeNull()
        ->and($report['total_value_cents'])->toBeNull()
        ->and(fn () => $this->reports->stockStatus($this->company, $this->west->id))->toThrow(AuthorizationException::class);

    inventoryReportBalance($this->main, 1, 54321);
    $component = Livewire::test('pages::reports.inventory-stock-status', ['company' => $this->company])
        ->assertSee('Blue bolt')->assertDontSee('Restricted West')->assertDontSee('543.21');
    ob_start();
    $component->instance()->exportCsv()->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain('Blue bolt')->not->toContain('Restricted West', '543.21', '6543.21', __('inventory_reports.unit_cost'));
    $component->set('warehouseId', $this->west->id)->assertForbidden();
    Livewire::test('pages::inventory.item-history', ['company' => $this->company, 'item' => $this->item])
        ->assertDontSee('Restricted West')->assertDontSee('543.21')->assertDontSee('6,543.21');
});

it('includes unsettled transfer portions once and requires both endpoints for quantity and cost', function () {
    $date = $this->company->currentDateTime()->subDays(3)->toDateString();
    app(InventoryCostingFactory::class)->for($this->company)->recordReceipt(
        $this->item, '10', 125, MovementContext::for($date, warehouseId: $this->main->id),
    );
    $action = app(ProcessStockTransfer::class);
    $lines = ['lines' => [['item_id' => $this->item->id, 'quantity' => '4']]];
    $transfer = $action->handle($this->company, 'create', $lines + [
        'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $this->west->id, 'transfer_date' => $date,
    ], (string) Str::uuid());
    $action->handle($this->company, 'approve', [], (string) Str::uuid(), $transfer->id);
    $action->handle($this->company, 'ship', $lines + ['event_date' => $date], (string) Str::uuid(), $transfer->id);
    $action->handle($this->company, 'receive', [
        'shipment_id' => $transfer->events()->where('action', 'ship')->sole()->id,
        'lines' => [['item_id' => $this->item->id, 'quantity' => '1']],
    ], (string) Str::uuid(), $transfer->id);

    $current = $this->reports->valuationSummary($this->company);
    expect($current['transit']->sole())->toMatchArray(['qty' => 3.0, 'value_cents' => 375])
        ->and($current['physical_value_cents'])->toBe(875)
        ->and($current['total_value_cents'])->toBe(1250)
        ->and($this->reports->valuationSummary($this->company, asOf: $date)['transit_value_cents'])->toBe(500);

    $user = customSectionsMember($this->company, [Section::Inventory, Section::Reports]);
    WarehouseMember::create(['user_id' => $user->id, 'warehouse_id' => $this->main->id, 'can_view' => true, 'can_cost' => true]);
    $this->actingAs($user);
    $restricted = $this->reports->valuationSummary($this->company);
    expect($restricted['transit'])->toBeEmpty()->and($restricted['ledger_cents'])->toBeNull();
    WarehouseMember::create(['user_id' => $user->id, 'warehouse_id' => $this->west->id, 'can_view' => true, 'can_cost' => false]);
    $mixed = $this->reports->valuationSummary($this->company, $this->main->id);
    expect($mixed['physical_value_cents'])->toBe(750)
        ->and($mixed['transit']->sole()['value_cents'])->toBeNull()
        ->and($mixed['total_value_cents'])->toBeNull();
});

it('keeps warehouse and stock query counts bounded as the catalog grows', function () {
    $countQueries = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->reports->snapshot($this->company, valuation: true);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $initial = $countQueries();
    Item::factory()->tracked()->count(32)->create(['company_id' => $this->company->id]);
    foreach (range(1, 6) as $i) {
        Warehouse::create(['code' => 'N-'.$i, 'name' => 'North '.$i]);
    }
    expect($countQueries())->toBeLessThanOrEqual($initial);
});
