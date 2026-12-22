<?php

use App\Actions\Inventory\SaveItemCodes;
use App\Actions\MasterData\SaveItem;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Item;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\BarcodeResolver;
use App\Services\Inventory\WarehouseAccess;
use App\Services\OpeningBalances\Importers\InventoryOpeningBalanceCompanyImporter;
use App\Services\Printing\BarcodeLabels;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true]);
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
    $this->item = Item::factory()->tracked()->create(['name' => 'Milk', 'sku' => 'MILK']);
    $this->codes = app(SaveItemCodes::class);
    $this->codes->handle($this->item, [
        'base_unit' => 'bottle',
        'units' => [['name' => 'case', 'factor' => '12']],
        'barcodes' => [
            ['code' => '036000291452', 'type' => 'gtin'],
            ['code' => '0001A', 'unit' => 'case', 'type' => 'code128'],
        ],
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('matches the exact active barcode before a unique SKU and preserves leading zeros', function () {
    $companyId = $this->company->id;
    Item::factory()->create(['sku' => '0001A']);
    expect(BarcodeResolver::resolve($companyId, "0001A\r\n"))->toBe([
        'item_id' => $this->item->id, 'quantity' => '12.0000', 'unit' => 'case', 'name' => 'Milk',
    ])->and(BarcodeResolver::resolve($companyId, '1A'))->toBeNull()
        ->and(BarcodeResolver::resolve($companyId, '0001a'))->toBeNull()
        ->and(BarcodeResolver::resolve($companyId, '036000291452')['quantity'])->toBe('1.0000')
        ->and(BarcodeResolver::resolve($companyId, 'MILK')['unit'])->toBe('bottle');

    Item::factory()->create(['sku' => 'MILK']);
    $this->item->barcodes()->where('code', '0001A')->first()->update(['is_active' => false]);
    expect(BarcodeResolver::resolve($companyId, 'MILK'))->toBeNull()
        ->and(BarcodeResolver::resolve($companyId, '0001A'))->toBeNull();
});

it('rejects invalid GTINs, changed pack sizes, other units and reassigned barcodes', function () {
    $other = Item::factory()->create();
    expect(fn () => $this->codes->handle($this->item, ['barcode' => '036000291453', 'barcode_type' => 'gtin']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->codes->handle($this->item, ['units' => [['name' => 'case', 'factor' => '24']]]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->codes->handle($other, ['barcodes' => [['code' => 'BOX', 'unit' => 'case']]]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->codes->handle($other, ['barcode' => '0001A']))
        ->toThrow(ValidationException::class)
        ->and($other->units()->count())->toBe(0);
});

it('isolates identical codes and item IDs across tenants', function () {
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    expect(BarcodeResolver::resolve($other->id, '0001A'))->toBeNull();
    $second = Item::factory()->create();
    $this->codes->handle($second, ['barcode' => '0001A']);
    expect(BarcodeResolver::resolve($other->id, '0001A')['item_id'])->toBe($second->id)
        ->and(BarcodeResolver::resolve($this->company->id, '0001A'))->toBeNull();
});

it('previews warehouse packs at the same value and rejects mismatched or inaccessible rows', function () {
    WarehouseAccess::main($this->company->id);
    Warehouse::create(['name' => 'East', 'code' => 'EAST']);
    $file = UploadedFile::fake()->createWithContent('inventory.csv',
        "sku,barcode,unit,warehouse_code,qty_on_hand,unit_cost\nMILK,0001A,case,EAST,2,12.00\nMILK,0001A,bottle,EAST,1,12\nMILK,,,TRANSIT,1,12\nMILK,,,,1,12\n");
    $result = app(InventoryOpeningBalanceCompanyImporter::class)->previewForCompany($file->getRealPath(), $this->company);
    expect($result->summary['accepted'])->toBe(1)
        ->and($result->summary['total_value_cents'])->toBe(2400)
        ->and($result->previewRows[0])->toMatchArray(['warehouse_code' => 'EAST', 'qty' => '24.0000', 'unit_cost' => '1.00', 'action' => 'create'])
        ->and($result->errors)->toHaveCount(3);
});

it('blocks disabling tracking even when the company total is zero but units are reserved', function () {
    DB::table('stock_balances')->insert([
        'warehouse_id' => WarehouseAccess::main($this->company->id)->id, 'item_id' => $this->item->id,
        'company_id' => $this->company->id, 'on_hand' => 0, 'reserved' => 1, 'value_cents' => 0, 'version' => 1,
    ]);
    expect(fn () => app(SaveItem::class)->handle(['name' => 'Milk', 'income_account_id' => null, 'track_inventory' => false], $this->item))
        ->toThrow(ValidationException::class)
        ->and($this->item->refresh()->track_inventory)->toBeTrue();
});

it('selects the scanned pack and produces printable label PDFs', function () {
    $barcode = $this->item->barcodes()->where('code', '0001A')->firstOrFail();
    Livewire::test('pages::inventory.barcodes', ['company' => $this->company])
        ->set('scan', '0001A')->call('lookup')->assertSet('barcodeId', $barcode->id)
        ->set('format', 'thermal')->call('download')->assertFileDownloaded('labels-thermal.pdf');
    $pdf = app(BarcodeLabels::class)->forItem($this->company, $barcode->id, 25, 'a4');
    expect($pdf)->toStartWith('%PDF-')
        ->and(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBe(2);
});
