<?php

use App\Actions\Inventory\ProcessStockTransfer;
use App\Enums\AccountSubtype;
use App\Enums\CompanyBackupStatus;
use App\Enums\CompanyRestoreStatus;
use App\Enums\CompanyRole;
use App\Jobs\ExportCompanyDataJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use App\Models\Item;
use App\Models\Membership;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Backup\CompanyExporter;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Restore\CompanyImporter;
use App\Services\Restore\Exceptions\BundleValidationException;
use App\Services\Restore\IdMapper;
use App\Services\Restore\RowTransformer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    $this->source = Company::factory()->create(['features_inventory' => true, 'costing_method' => 'fifo']);
    $this->owner = User::factory()->create();
    Membership::create(['company_id' => $this->source->id, 'user_id' => $this->owner->id, 'role' => CompanyRole::Owner]);
    $this->actingAs($this->owner);
    app()->instance('current_company', $this->source);
    $this->main = WarehouseAccess::main($this->source->id);
    $this->item = Item::factory()->tracked()->create([
        'inventory_asset_account_id' => Account::where('subtype', AccountSubtype::Inventory)->firstOrFail()->id,
        'cogs_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold)->firstOrFail()->id,
        'reorder_point' => '2.0000',
    ]);
    $this->date = $this->source->currentDateTime()->subDay()->toDateString();
    app(InventoryCostingFactory::class)->for($this->source)->recordReceipt(
        $this->item, '8', 125, MovementContext::for($this->date, warehouseId: $this->main->id),
    );
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function exportInventoryFixture(?Company $workerContext = null): CompanyBackup
{
    $backup = CompanyBackup::create([
        'requested_by_user_id' => test()->owner->id, 'status' => CompanyBackupStatus::Pending,
        'app_version' => config('version.app'), 'schema_version' => config('version.schema'),
    ]);
    if ($workerContext) {
        app()->instance('current_company', $workerContext);
    }
    (new ExportCompanyDataJob($backup))->handle(app(CompanyExporter::class));

    return $backup->refresh();
}

function importInventoryFixture(CompanyBackup $backup): Company
{
    $restore = app(CompanyImporter::class)->import(CompanyRestore::create([
        'requested_by_user_id' => test()->owner->id, 'status' => CompanyRestoreStatus::Pending,
        'file_path' => $backup->file_path, 'disk' => $backup->disk,
    ]));
    $copy = Company::findOrFail($restore->company_id);
    app()->instance('current_company', $copy);

    return $copy;
}

it('restores a partially settled FIFO shipment, grants, barcodes and blind counts onto local IDs', function () {
    $west = Warehouse::create(['code' => 'WEST', 'name' => 'West']);
    $this->source->forceFill(['default_warehouse_id' => $west->id])->saveQuietly();
    WarehouseMember::create(['warehouse_id' => $west->id, 'user_id' => $this->owner->id, 'can_view' => true]);
    $unit = $this->item->units()->create(['name' => 'box', 'factor' => 4]);
    $this->item->barcodes()->create(['item_unit_id' => $unit->id, 'code' => '01234', 'type' => 'code128']);
    $action = app(ProcessStockTransfer::class);
    $lines = fn (int $qty) => ['lines' => [['item_id' => $this->item->id, 'quantity' => $qty]]];
    $transfer = $action->handle($this->source, 'create', $lines(6) + [
        'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $west->id, 'transfer_date' => $this->date,
    ], 'create');
    $action->handle($this->source, 'approve', [], 'approve', $transfer->id);
    $action->handle($this->source, 'ship', $lines(4), 'ship', $transfer->id);
    $ship = $transfer->events()->where('action', 'ship')->sole();
    $action->handle($this->source, 'receive', $lines(1) + ['shipment_id' => $ship->id], 'receive', $transfer->id);
    $count = StockCount::create(['warehouse_id' => $west->id, 'counted_by_user_id' => $this->owner->id]);
    $count->lines()->create(['item_id' => $this->item->id, 'snapshot_qty' => 1, 'snapshot_version' => 7]);

    // A second tenant's count lines lack a direct company_id.
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $foreign = StockCount::create(['warehouse_id' => WarehouseAccess::main($other->id)->id]);
    $foreign->lines()->create(['item_id' => Item::factory()->tracked()->create()->id, 'snapshot_qty' => 9, 'snapshot_version' => 2]);
    app()->instance('current_company', $this->source);

    $backup = exportInventoryFixture($other);
    expect(app('current_company'))->toBe($other)
        ->and($backup->row_counts['stock_count_lines'])->toBe(1);
    $copy = importInventoryFixture($backup);
    $local = StockTransfer::sole();
    $item = Item::findOrFail($local->lines()->sole()->item_id);
    $dispatch = $local->events()->where('action', 'ship')->sole();
    $receipt = $local->events()->where('action', 'receive')->sole();
    $part = $dispatch->shipmentLines()->sole();
    $issue = StockMovement::findOrFail($part->issue_movement_id);
    $allocation = $part->allocations()->sole();
    $snapshot = StockCount::sole()->lines()->sole();
    expect($copy->default_warehouse_id)->toBe($local->to_warehouse_id)->not->toBe($west->id)
        ->and(WarehouseMember::sole()->warehouse_id)->toBe($copy->default_warehouse_id)
        ->and($item->id)->not->toBe($this->item->id)
        ->and($item->barcodes()->sole()->item_unit_id)->toBe($item->units()->where('name', 'box')->sole()->id)
        ->and($snapshot->snapshot_qty)->toBe('1.0000')
        ->and($snapshot->snapshot_version)->toBe(7)
        ->and($snapshot->item_id)->toBe($item->id)
        ->and($receipt->shipment_id)->toBe($dispatch->id)->not->toBe($ship->id)
        ->and($dispatch->request_hash)->toBe($ship->request_hash)
        ->and($dispatch->details[0]['item_id'])->toBe($item->id)
        ->and($dispatch->details[0]['movement_ids'])->toBe([$issue->id])
        ->and($issue->source_id)->toBe($dispatch->id)
        ->and($issue->source_line_id)->toBe($local->lines()->sole()->id)
        ->and($issue->warehouse_id)->toBe($local->from_warehouse_id)
        ->and($issue->consumed_layers[0]['layer_id'])->toBe($part->source_layer_id)
        ->and(DB::table('stock_layers')->find($part->source_layer_id)->company_id)->toBe($copy->id)
        ->and($part->remaining_cents)->toBe(375)
        ->and($allocation->stock_transfer_event_id)->toBe($receipt->id)
        ->and($allocation->receipt_movement_id)->toBe($receipt->details[0]['movement_ids'][0])
        ->and((float) DB::table('stock_balances')->where('company_id', $copy->id)->sum('reserved'))->toBe(2.0);
});

it('upgrades a pre-warehouse bundle without replaying stock postings', function () {
    $backup = exportInventoryFixture();
    $zip = new ZipArchive;
    $zip->open(Storage::disk($backup->disk)->path($backup->file_path));
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    foreach (['warehouses', 'stock_balances'] as $table) {
        $zip->deleteName("data/{$table}.jsonl");
        unset($manifest['tables'][$table]);
    }
    foreach (['companies', 'stock_movements', 'stock_layers'] as $table) {
        $path = "data/{$table}.jsonl";
        $row = json_decode($zip->getFromName($path), true);
        unset($row['default_warehouse_id'], $row['warehouse_id'], $row['value_remaining_cents']);
        $data = json_encode($row)."\n";
        $zip->addFromString($path, $data);
        $manifest['tables'][$table]['sha256'] = hash('sha256', $data);
    }
    $zip->addFromString('manifest.json', json_encode($manifest));
    $zip->close();

    $copy = importInventoryFixture($backup);
    $main = Warehouse::where('code', 'MAIN')->sole();
    $balance = DB::table('stock_balances')->where('company_id', $copy->id)->sole();
    expect(Warehouse::where('code', 'TRANSIT')->exists())->toBeTrue()
        ->and($copy->default_warehouse_id)->toBe($main->id)
        ->and(StockMovement::sole()->warehouse_id)->toBe($main->id)
        ->and(DB::table('stock_layers')->where('company_id', $copy->id)->sole()->value_remaining_cents)->toBe(1000)
        ->and($balance->warehouse_id)->toBe($main->id)
        ->and((float) $balance->on_hand)->toBe(8.0)
        ->and($balance->value_cents)->toBe(1000);
});

it('rejects unrelated sites and never assigns unmatched grants to the importer', function () {
    $rows = new RowTransformer(new IdMapper, [], $this->owner->id, $this->source->id);
    expect(fn () => $rows->transform('sales_order_lines', ['warehouse_id' => $this->main->id]))
        ->toThrow(BundleValidationException::class)
        ->and($rows->transform('warehouse_members', ['user_id' => 42, 'warehouse_id' => 52])['skip'])->toBeTrue()
        ->and($rows->transform('recurring_documents', ['warehouse_authorized_by_user_id' => 42])['row']['warehouse_authorized_by_user_id'])
        ->toBeNull();
});
