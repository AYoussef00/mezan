<?php

use App\Actions\Recurring\SaveRecurringDocument;
use App\Actions\Sales\SaveInvoiceTemplate;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceTemplate;
use App\Models\Item;
use App\Models\RecurringDocument;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Recurring\RecurringDocumentGenerator;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['features_inventory' => true]);
    app()->instance('current_company', $this->company);
    $this->editor = editLockMember($this->company, CompanyRole::Admin);
    $this->actingAs($this->editor);
    $this->main = WarehouseAccess::main($this->company->id);
    $this->today = $this->company->currentDateTime()->startOfDay();
    $this->item = Item::factory()->tracked()->create([
        'income_account_id' => Account::where('subtype', AccountSubtype::Income->value)->firstOrFail()->id,
        'expense_account_id' => Account::where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail()->id,
    ]);
    $this->data = [
        'name' => 'Stock replenishment',
        'document_type' => 'invoice',
        'contact_id' => Contact::create(['display_name' => 'Trading Co', 'is_customer' => true, 'is_vendor' => true])->id,
        'frequency' => 'weekly',
        'start_date' => $this->today->toDateString(),
        'end_type' => 'never',
        'lines' => [[
            'item_id' => $this->item->id, 'account_id' => $this->item->income_account_id,
            'quantity' => '2', 'unit_price_cents' => 2500,
        ]],
    ];
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('uses the selected site on scheduled drafts and clears the worker identity', function (string $type) {
    $site = Warehouse::create(['code' => 'WEST', 'name' => 'West depot']);
    $this->data['document_type'] = $type;
    if ($type === 'bill') {
        $this->data['lines'][0]['account_id'] = $this->item->expense_account_id;
    }
    $this->data['lines'][0]['warehouse_id'] = $site->id;
    $schedule = app(SaveRecurringDocument::class)->handle($this->data);
    expect($schedule->lines->sole()->warehouse_id)->toBe($site->id);

    auth()->guard()->forgetUser();
    app()->forgetInstance('current_company');
    $draft = app(RecurringDocumentGenerator::class)->generateDue($schedule, $this->today)->sole();

    expect($draft)->toBeInstanceOf($type === 'bill' ? Bill::class : Invoice::class)
        ->and($draft->lines->sole()->warehouse_id)->toBe($site->id)
        ->and($draft->journal_entry_id)->toBeNull()
        ->and(auth()->guest())->toBeTrue()
        ->and(app()->bound('current_company'))->toBeFalse();
})->with(['invoice', 'bill']);

it('keeps legacy single-site schedules working but pauses them when a second site opens', function () {
    auth()->guard()->forgetUser();
    $schedule = app(SaveRecurringDocument::class)->handle($this->data);
    $generator = app(RecurringDocumentGenerator::class);
    $draft = $generator->generateDue($schedule, $this->today)->sole();
    expect($draft->lines->sole()->warehouse_id)->toBe($this->main->id);

    Warehouse::create(['code' => 'WEST', 'name' => 'West depot']);
    $next = $this->today->addWeek();
    expect($generator->generateDue($schedule, $next))->toBeEmpty()
        ->and($schedule->refresh()->is_active)->toBeFalse()
        ->and($schedule->paused_reason)->toBe(__('recurring_stock.paused'))
        ->and($schedule->next_run_date->toDateString())->toBe($next->toDateString())
        ->and($schedule->occurrences_generated)->toBe(1)
        ->and(Invoice::count())->toBe(1);
});

it('rechecks the authorizing member before automated posting and cannot borrow their permissions manually', function () {
    $site = Warehouse::create(['code' => 'WEST', 'name' => 'West depot']);
    $this->data['lines'][0]['warehouse_id'] = $site->id;
    $this->data['automation_mode'] = 'post';
    $schedule = app(SaveRecurringDocument::class)->handle($this->data);
    $generator = app(RecurringDocumentGenerator::class);

    $other = editLockMember($this->company, CompanyRole::Admin);
    $receiveOnly = [
        'company_id' => $this->company->id, 'warehouse_id' => $site->id,
        'can_view' => true, 'can_receive' => true, 'can_issue' => false,
    ];
    WarehouseMember::create(['user_id' => $other->id] + $receiveOnly);
    $this->actingAs($other);
    expect(fn () => $generator->generateOne($schedule))->toThrow(RuntimeException::class, __('recurring_stock.paused'));
    auth()->guard()->forgetUser();

    WarehouseMember::create(['user_id' => $this->editor->id] + $receiveOnly);
    expect($generator->generateDue($schedule, $this->today))->toBeEmpty()
        ->and($schedule->refresh()->is_active)->toBeFalse()
        ->and($schedule->occurrences_generated)->toBe(0)
        ->and(Invoice::count())->toBe(0)
        ->and(auth()->guest())->toBeTrue();
});

it('requires explicit selection even with one visible site and distinguishes issue from receive', function () {
    $site = Warehouse::create(['code' => 'WEST', 'name' => 'West depot']);
    WarehouseMember::create([
        'company_id' => $this->company->id, 'user_id' => $this->editor->id, 'warehouse_id' => $site->id,
        'can_view' => true, 'can_receive' => true, 'can_issue' => false,
    ]);

    $this->data['lines'][0]['warehouse_id'] = $site->id;
    expect(fn () => app(SaveInvoiceTemplate::class)->handle($this->data))->toThrow(ValidationException::class)
        ->and(fn () => app(SaveRecurringDocument::class)->handle($this->data))->toThrow(ValidationException::class);

    Livewire::test('pages::recurring.form', ['company' => $this->company])
        ->set('document_type', 'bill')
        ->call('selectContact', $this->data['contact_id'])
        ->set('lines.0.item_id', $this->item->id)
        ->assertSee('West depot')
        ->assertSet('lines.0.warehouse_id', null)
        ->call('save')->assertHasErrors(['lines.0.warehouse_id'])
        ->set('lines.0.warehouse_id', $site->id)
        ->call('save')->assertHasNoErrors();

    expect(RecurringDocument::sole()->lines->sole()->warehouse_id)->toBe($site->id);
});

it('round-trips a warehouse through template editing, applying and saving from an invoice', function () {
    $site = Warehouse::create(['code' => 'WEST', 'name' => 'West depot']);
    Livewire::test('pages::invoice-templates.form', ['company' => $this->company])
        ->set('name', 'West order')
        ->set('lines.0.item_id', $this->item->id)
        ->call('save')->assertHasErrors(['lines.0.warehouse_id'])
        ->set('lines.0.warehouse_id', $site->id)
        ->call('save')->assertHasNoErrors();
    $template = InvoiceTemplate::sole();

    Livewire::test('pages::invoice-templates.form', ['company' => $this->company, 'invoiceTemplate' => $template])
        ->assertSet('lines.0.warehouse_id', $site->id);
    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('template_id', $template->id)
        ->assertSet('lines.0.warehouse_id', $site->id)
        ->set('template_name', 'Copy')
        ->call('saveAsTemplate')->assertHasNoErrors();
    expect(InvoiceTemplate::where('name', 'Copy')->sole()->lines->sole()->warehouse_id)->toBe($site->id);

    $site->update(['is_active' => false]);
    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('template_id', $template->id)
        ->assertHasErrors(['template_id'])
        ->assertSet('lines.0.item_id', null);
});
