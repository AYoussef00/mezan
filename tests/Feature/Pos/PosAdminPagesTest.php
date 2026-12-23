<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\PosRegister;
use App\Models\User;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Pos\PosAccounts;
use App\Services\Pos\PosDevices;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::SaudiArabia)->create(['features_pos' => true]);
    app()->instance('current_company', $this->company);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->owner);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('creates a register with its own drawer account and an offline-checkable PIN', function () {
    Livewire::test('pages::pos.registers', ['company' => $this->company])
        ->call('openCreate')
        ->set('name', 'Front counter')
        ->set('code', 'r01')
        ->set('pin', '2468')
        ->set('maxDiscount', '10')
        ->call('save')
        ->assertHasNoErrors();

    $register = PosRegister::sole();
    $drawer = Account::find($register->cash_account_id);
    expect($register->code)->toBe('R01')
        ->and($register->warehouse_id)->toBe(WarehouseAccess::main($this->company->id)->id)
        ->and($drawer->code)->toBe('POS-CASH-R01')
        ->and($drawer->subtype)->toBe(AccountSubtype::Bank)
        ->and(PosRegister::hashPin('2468', $register->manager_pin_salt))->toBe($register->manager_pin_hash);
});

it('offers a card method at the register only once it settles to an account', function () {
    $mada = PaymentMethod::where('name', 'mada')->firstOrFail();
    $register = PosRegister::create([
        'company_id' => $this->company->id, 'name' => 'Bar', 'code' => 'BAR',
        'cash_account_id' => PosAccounts::drawer($this->company, 'BAR', 'Bar'),
    ]);
    $offered = fn () => collect(App\Services\Pos\PosCatalog::paymentMethods($this->company, $register))->pluck('id');

    expect($offered())->not->toContain($mada->id);

    Livewire::test('pages::pos.registers', ['company' => $this->company])
        ->call('cardClearing', $mada->id)
        ->set("methods.{$mada->id}.kind", 'card')
        ->call('saveMethods')
        ->assertHasNoErrors();

    expect($mada->refresh()->account_id)->toBe(PosAccounts::cardClearing($this->company))
        ->and($offered())->toContain($mada->id);
});

it('seeds cash and card types for a new company', function () {
    expect(PaymentMethod::where('name', 'Cash')->value('kind'))->toBe('cash')
        ->and(PaymentMethod::where('name', 'mada')->value('kind'))->toBe('card')
        ->and(PaymentMethod::where('name', 'Cheque')->value('kind'))->toBe('other');
});

it('unpairs a device from the back office', function () {
    $register = PosRegister::create([
        'company_id' => $this->company->id, 'name' => 'Bar', 'code' => 'BAR',
        'cash_account_id' => PosAccounts::drawer($this->company, 'BAR', 'Bar'),
    ]);
    PosDevices::pair($register, 'Tablet');

    Livewire::test('pages::pos.registers', ['company' => $this->company])->call('unpair', $register->id);

    expect($register->refresh()->isPaired())->toBeFalse();
});

it('keeps accountants out of register setup', function () {
    $accountant = User::factory()->create();
    $this->company->members()->attach($accountant, ['role' => CompanyRole::Accountant->value]);
    $this->actingAs($accountant);

    $this->get(route('pos.registers.index', $this->company))->assertForbidden();
    $this->get(route('pos.sessions.index', $this->company))->assertForbidden();
});

it('renders the shifts page and the cashier shell', function () {
    $this->get(route('pos.sessions.index', $this->company))->assertOk();
    $this->get(route('pos.terminal', $this->company))->assertOk()->assertSee('pos-app', false);
    $this->get(route('pos.worker', $this->company))->assertOk()->assertHeader('Service-Worker-Allowed');
    $this->get(route('pos.manifest', $this->company))->assertOk()->assertJsonPath('display', 'standalone');
});

it('hides POS when disabled and auto-enables it when industry is set to restaurant in settings', function () {
    $this->company->update(['industry' => \App\Enums\Industry::General, 'features_pos' => false]);

    $this->get(route('pos.terminal', $this->company))->assertForbidden();
    $this->get(route('pos.registers.index', $this->company))->assertForbidden();

    $navKeys = fn () => collect(\App\Support\Navigation\SidebarNavCatalog::forUser($this->company->fresh(), $this->owner))
        ->flatMap(fn ($group) => collect($group['items'])->pluck('key'))
        ->all();

    expect($navKeys())->not->toContain('sales.pos_terminal');

    Livewire::test('pages::companies.edit', ['company' => $this->company])
        ->set('industry', \App\Enums\Industry::Restaurant->value)
        ->assertSet('featuresPos', true)
        ->call('updateCompany')
        ->assertHasNoErrors();

    $this->company->refresh();
    expect($this->company->industry)->toBe(\App\Enums\Industry::Restaurant)
        ->and($this->company->posEnabled())->toBeTrue()
        ->and($navKeys())->toContain('sales.pos_terminal')
        ->and($navKeys())->toContain('sales.pos_registers')
        ->and($navKeys())->toContain('sales.pos_sessions');

    $this->get(route('pos.terminal', $this->company))->assertOk();
});
