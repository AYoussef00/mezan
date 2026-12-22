<?php

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true]);
    $this->owner = editLockMember($this->company, CompanyRole::Owner);
    $this->actingAs($this->owner);
});

it('provisions the system pair once and never offers transit for user transactions', function () {
    $company = $this->company;
    $transit = WarehouseAccess::transit($company->id);
    $main = WarehouseAccess::main($company->id);

    expect($company->refresh()->default_warehouse_id)->toBe($main->id)
        ->and($main->code)->toBe('MAIN')
        ->and($transit->code)->toBe('TRANSIT')
        ->and(Warehouse::where('company_id', $company->id)->count())->toBe(2)
        ->and(WarehouseAccess::visible($company)->pluck('id')->all())->toBe([$main->id])
        ->and(WarehouseAccess::resolve($company->id)->id)->toBe($main->id)
        ->and(WarehouseAccess::can($company, $transit->id))->toBeFalse()
        ->and(WarehouseAccess::can($company, $main->id, 'unknown'))->toBeFalse();

    foreach (WarehouseMember::ABILITIES as $ability) {
        expect(WarehouseAccess::can($company, $main->id, $ability))->toBeTrue();
    }
    expect(fn () => WarehouseAccess::resolve($company->id, $transit->id, 'receive'))->toThrow(AuthorizationException::class)
        ->and(fn () => $main->update(['is_active' => false]))->toThrow(ValidationException::class);
});

it('honours membership, section ceilings and the bound company', function () {
    $company = $this->company;
    $main = WarehouseAccess::main($company->id);
    $other = Company::factory()->create();
    $foreign = WarehouseAccess::main($other->id);
    $customer = customSectionsMember($company, [Section::Customers]);
    $outsider = User::factory()->create();
    $company->memberships()->where('user_id', $customer->id)->firstOrFail()->update(['allowed_sections' => ['customers']]);

    expect(WarehouseAccess::can($company, $main->id, 'issue', $customer))->toBeTrue()
        ->and(WarehouseAccess::can($company, $main->id, 'approve', $customer))->toBeFalse()
        ->and(WarehouseAccess::can($company, $main->id, 'cost', $customer))->toBeFalse()
        ->and(WarehouseAccess::visible($company, $outsider))->toBeEmpty()
        ->and(WarehouseAccess::can($company, $foreign->id))->toBeFalse()
        ->and(fn () => WarehouseAccess::resolve($company->id, $foreign->id))->toThrow(AuthorizationException::class);

    $other->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $company);
    expect(WarehouseAccess::visible($other))->toBeEmpty()
        ->and(fn () => WarehouseAccess::resolve($other->id, $foreign->id))->toThrow(AuthorizationException::class);
});

it('requires an explicit choice for multi-site companies even with one granted warehouse', function () {
    $company = $this->company;
    $member = customSectionsMember($company, [Section::Inventory]);
    $main = WarehouseAccess::main($company->id);
    $site = Warehouse::create(['company_id' => $company->id, 'code' => 'WEST', 'name' => 'West']);
    $this->actingAs($member);

    expect(WarehouseAccess::visible($company))->toHaveCount(2);
    WarehouseMember::create([
        'company_id' => $company->id, 'user_id' => $member->id, 'warehouse_id' => $site->id,
        'can_view' => true, 'can_count' => true,
    ]);

    expect(WarehouseAccess::visible($company)->pluck('id')->all())->toBe([$site->id])
        ->and(WarehouseAccess::resolve($company->id, $site->id, 'count')->id)->toBe($site->id)
        ->and(fn () => WarehouseAccess::resolve($company->id))->toThrow(ValidationException::class)
        ->and(fn () => WarehouseAccess::resolve($company->id, $site->id, 'issue'))->toThrow(AuthorizationException::class)
        ->and(fn () => WarehouseAccess::resolve($company->id, $main->id))->toThrow(AuthorizationException::class);

    $site->update(['is_active' => false]);
    expect(WarehouseAccess::visible($company))->toBeEmpty()
        ->and(WarehouseAccess::can($company, $site->id, 'count'))->toBeFalse();
});

it('lets only owners switch between explicit grants, deny-all and inherited access', function () {
    $company = $this->company;
    $member = editLockMember($company, CompanyRole::Admin);
    $main = WarehouseAccess::main($company->id);
    app()->instance('current_company', $company);

    $page = Livewire::test('pages::inventory.warehouses', ['company' => $company])
        ->call('openPermissions')->set('memberId', $member->id)
        ->set('restricted', true)->set("grants.{$main->id}.view", true)
        ->set("grants.{$main->id}.receive", true)->call('savePermissions')->assertHasNoErrors();
    expect(WarehouseAccess::can($company, $main->id, 'receive', $member))->toBeTrue()
        ->and(WarehouseAccess::can($company, $main->id, 'issue', $member))->toBeFalse();

    $page->set('grants', [])->call('savePermissions')->assertHasNoErrors();
    expect(WarehouseAccess::visible($company, $member))->toBeEmpty();

    $page->set('restricted', false)->call('savePermissions')->assertHasNoErrors();
    expect(WarehouseAccess::can($company, $main->id, 'issue', $member))->toBeTrue();

    $this->actingAs($member);
    Livewire::test('pages::inventory.warehouses', ['company' => $company])->call('savePermissions')->assertForbidden();
});

it('validates warehouse details and excludes quarantine from the stock selector', function () {
    $company = $this->company;
    $foreignLocation = Location::create(['company_id' => Company::factory()->create()->id, 'name' => 'Other']);
    app()->instance('current_company', $company);

    Livewire::test('pages::inventory.warehouses', ['company' => $company])
        ->call('openCreate')->set('name', 'Quality checks')->set('code', 'qc')->set('kind', 'quarantine')
        ->set('locationId', $foreignLocation->id)->call('save')->assertHasErrors(['locationId'])
        ->set('locationId', null)->call('save')->assertHasNoErrors()->assertSee('Quality checks');

    expect(Warehouse::where('code', 'QC')->firstOrFail()->kind)->toBe('quarantine')
        ->and(WarehouseAccess::visible($company)->pluck('code')->all())->toBe(['MAIN']);
});

it('blocks deactivation for reservations and historical movements even when stock is zero', function () {
    $company = $this->company;
    app()->instance('current_company', $company);
    $site = Warehouse::create(['code' => 'WEST', 'name' => 'West']);
    $keys = ['company_id' => $company->id, 'warehouse_id' => $site->id, 'item_id' => Item::factory()->tracked()->create()->id];
    DB::table('stock_balances')->insert($keys + ['on_hand' => 0, 'reserved' => 1, 'value_cents' => 0, 'version' => 1]);

    expect(fn () => $site->update(['is_active' => false]))->toThrow(ValidationException::class);

    DB::table('stock_balances')->where($keys)->update(['reserved' => 0]);
    DB::table('stock_movements')->insert($keys + [
        'movement_date' => today(), 'qty_change' => -1, 'unit_cost_cents' => 100, 'total_cost_cents' => -100,
    ]);
    expect(fn () => $site->refresh()->update(['is_active' => false]))->toThrow(ValidationException::class)
        ->and($site->refresh()->is_active)->toBeTrue();
});
