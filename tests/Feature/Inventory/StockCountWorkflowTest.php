<?php

use App\Actions\Inventory\SaveStockAdjustment;
use App\Actions\Inventory\StockCountWorkflow;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Posting\StockAdjustmentPoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true, 'costing_method' => 'weighted_average']);
    $this->counter = editLockMember($this->company, CompanyRole::Admin);
    $this->approver = editLockMember($this->company, CompanyRole::Owner);
    app()->instance('current_company', $this->company);
    $this->actingAs($this->counter);
    $this->main = WarehouseAccess::main($this->company->id);
    $this->site = Warehouse::create(['code' => 'WEST', 'name' => 'West']);
    $this->item = Item::factory()->tracked()->create([
        'inventory_asset_account_id' => Account::where('subtype', AccountSubtype::Inventory->value)->firstOrFail()->id,
        'cogs_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail()->id,
    ]);
    $this->workflow = app(StockCountWorkflow::class);
});

afterEach(function () {
    app()->forgetInstance('current_api_key');
    app()->forgetInstance('current_company');
});

function countOpeningStock(): StockAdjustment
{
    $adjustment = app(SaveStockAdjustment::class)->handle([
        'adjustment_date' => today()->toDateString(),
        'reason' => 'opening_balance',
        'lines' => [[
            'warehouse_id' => test()->site->id, 'item_id' => test()->item->id,
            'qty_change' => '5', 'unit_cost_cents' => 200,
        ]],
    ]);
    app(StockAdjustmentPoster::class)->post($adjustment);

    return $adjustment;
}

it('keeps blanks distinct from zero and closes exact counts without stock or GL activity', function () {
    $count = $this->workflow->start($this->site->id, [$this->item->id]);
    expect($count->lines->first()->counted_qty)->toBeNull()
        ->and(fn () => $this->workflow->record($count->id, 1, [], true))->toThrow(ValidationException::class);

    $submitted = $this->workflow->record($count->id, 1, [['item_id' => $this->item->id, 'counted_qty' => 0]], true);
    expect($submitted->lines->first()->counted_qty)->toBe('0.0000')
        ->and(fn () => $this->workflow->approve($count->id, 2))->toThrow(AuthorizationException::class);
    $this->actingAs($this->approver);
    $result = $this->workflow->approve($count->id, 2);
    expect($result->status)->toBe('completed')
        ->and($result->stock_adjustment_id)->toBeNull()
        ->and(StockAdjustment::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0);
});

it('requires separate approval and a reason, posts one warehouse adjustment and rejects replays', function () {
    countOpeningStock();
    $count = $this->workflow->start($this->site->id, [$this->item->id]);
    $this->workflow->record($count->id, 1, [['item_id' => $this->item->id, 'counted_qty' => '3.75']], true);
    $this->actingAs($this->approver);
    expect(fn () => $this->workflow->approve($count->id, 2, '  '))->toThrow(ValidationException::class);
    $result = $this->workflow->approve($count->id, 2, 'Damaged');
    $adjustment = $result->adjustment;
    expect($result->status)->toBe('posted')
        ->and($result->approved_by_user_id)->toBe($this->approver->id)
        ->and($adjustment->journalEntry->totalDebitsCents())->toBe(250)
        ->and($adjustment->lines->sole()->warehouse_id)->toBe($this->site->id)
        ->and($adjustment->lines->sole()->qty_change)->toBe('-1.2500')
        ->and(fn () => $this->workflow->approve($count->id, 2, 'Damaged'))->toThrow(ValidationException::class)
        ->and(StockAdjustment::count())->toBe(2)
        ->and(StockMovement::where('warehouse_id', $this->site->id)->count())->toBe(2)
        ->and(StockMovement::where('warehouse_id', $this->main->id)->count())->toBe(0);
});

it('rejects a changed version even if quantities match and recounts from a fresh snapshot', function () {
    $count = $this->workflow->start($this->site->id, [$this->item->id]);
    $this->workflow->record($count->id, 1, [['item_id' => $this->item->id, 'counted_qty' => '1']], true);
    DB::table('stock_balances')->where('warehouse_id', $this->site->id)->increment('version');
    $this->actingAs($this->approver);
    expect(fn () => $this->workflow->approve($count->id, 2, 'Found', [$this->item->id => 100]))
        ->toThrow(ValidationException::class, __('stock_counts.stale'));
    $this->actingAs($this->counter);
    $restart = $this->workflow->recount($count->id, 2);
    expect($restart->status)->toBe('draft')
        ->and($restart->lines->first()->counted_qty)->toBeNull()
        ->and($restart->lines->first()->snapshot_version)->toBe($count->lines->first()->snapshot_version + 1)
        ->and(fn () => $this->workflow->record($count->id, 1, []))->toThrow(ValidationException::class);
});

it('refuses to consume reserved stock and leaves no partial adjustment', function () {
    countOpeningStock();
    DB::table('stock_balances')->where('warehouse_id', $this->site->id)->update(['reserved' => 3]);
    $count = $this->workflow->start($this->site->id, [$this->item->id]);
    $this->workflow->record($count->id, 1, [['item_id' => $this->item->id, 'counted_qty' => 2]], true);
    $this->actingAs($this->approver);
    expect(fn () => $this->workflow->approve($count->id, 2, 'Missing'))->toThrow(ValidationException::class, __('stock_counts.reserved'))
        ->and($count->fresh()->status)->toBe('submitted')
        ->and(StockAdjustment::count())->toBe(1);
});

it('rolls back the adjustment and approval together on posting failure', function () {
    $count = $this->workflow->start($this->site->id, [$this->item->id]);
    $this->workflow->record($count->id, 1, [['item_id' => $this->item->id, 'counted_qty' => 1]], true);
    $this->actingAs($this->approver);
    $this->company->forceFill(['lock_date' => today()->addDay()])->save();
    expect(fn () => $this->workflow->approve($count->id, 2, 'Found', [$this->item->id => 100]))
        ->toThrow(PeriodLockedException::class)
        ->and($count->fresh()->status)->toBe('submitted')
        ->and(StockAdjustment::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0);
});

it('keeps count entry blind, adds barcode scans in base units and does not silently zero missing lines', function () {
    countOpeningStock();
    Livewire::test('pages::inventory.counts', ['company' => $this->company])
        ->set('warehouseId', $this->site->id)->set('itemIds', [$this->item->id])->call('start')
        ->assertDontSee(__('stock_counts.snapshot'))->assertDontSee('5.0000')
        ->call('save', true)->assertHasErrors('count')
        ->set('barcode', $this->item->sku)->call('scan')
        ->set('barcode', $this->item->sku)->call('scan')
        ->assertSet("quantities.{$this->item->id}", '2.0000')
        ->call('save', true)->assertHasNoErrors()->assertSee(__('stock_counts.submitted'));
});

it('binds API counts to users, not bearer key identities, and reveals variances only for review', function () {
    $headers = fn ($user, $scope = 'inventory:write') => [
        'Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Counts', $user->id, [$scope])['plaintext'],
    ];
    $payload = ['warehouse_id' => $this->site->id, 'item_ids' => [$this->item->id]];
    $this->postJson('/api/v1/stock-counts', $payload, $headers($this->counter, 'inventory:read'))->assertForbidden();
    $id = $this->postJson('/api/v1/stock-counts', $payload, $headers($this->counter))->assertCreated()
        ->assertJsonMissingPath('data.lines.0.snapshot_qty')->json('data.id');
    $this->postJson("/api/v1/stock-counts/$id/submit", [
        'revision' => 1, 'lines' => [['item_id' => $this->item->id, 'counted_qty' => 2]],
    ], $headers($this->counter))->assertOk()->assertJsonMissingPath('data.lines.0.variance');
    $approval = ['revision' => 2, 'reason' => 'Found', 'unit_costs' => [$this->item->id => 100]];
    $this->postJson("/api/v1/stock-counts/$id/approve", $approval, $headers($this->counter))->assertForbidden();
    $this->getJson("/api/v1/stock-counts/$id", $headers($this->approver))->assertJsonPath('data.lines.0.variance', '2.0000');
    $this->postJson("/api/v1/stock-counts/$id/approve", $approval, $headers($this->approver))
        ->assertOk()->assertJsonPath('data.status', 'posted');
    $this->postJson("/api/v1/stock-counts/$id/approve", $approval, $headers($this->approver))->assertStatus(409);
});

it('hides the whole adjustment when one site is inaccessible and refuses replacing those lines', function () {
    $payload = [
        'adjustment_date' => today()->toDateString(), 'reason' => 'damage',
        'lines' => [
            ['warehouse_id' => $this->main->id, 'item_id' => $this->item->id, 'qty_change' => -1],
            ['warehouse_id' => $this->site->id, 'item_id' => $this->item->id, 'qty_change' => -1],
        ],
    ];
    $draft = app(SaveStockAdjustment::class)->handle($payload);
    WarehouseMember::create([
        'user_id' => $this->counter->id, 'warehouse_id' => $this->main->id,
        'can_view' => true, 'can_approve' => true, 'can_count' => true,
    ]);
    $key = CompanyApiKey::mint($this->company, 'Restricted', $this->counter->id, ['inventory:write']);
    $headers = ['Authorization' => 'Bearer '.$key['plaintext']];
    $this->getJson('/api/v1/stock-adjustments', $headers)->assertJsonPath('meta.total', 0);
    $url = '/api/v1/stock-adjustments/'.$draft->id;
    $this->getJson($url, $headers)->assertForbidden();
    array_pop($payload['lines']);
    $this->patchJson($url, $payload, $headers)->assertForbidden();
    $this->deleteJson($url, [], $headers)->assertForbidden();
    expect($draft->lines()->count())->toBe(2)
        ->and(fn () => $this->workflow->start($this->site->id, [$this->item->id]))->toThrow(AuthorizationException::class);
});
