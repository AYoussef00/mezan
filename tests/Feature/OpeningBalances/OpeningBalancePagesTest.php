<?php

use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Models\User;
use App\Services\OpeningBalances\CustomerOpeningBalanceSync;
use App\Services\OpeningBalances\VendorOpeningBalanceSync;
use App\Support\Navigation\SidebarNavCatalog;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    app()->forgetInstance('current_company');

    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->companyAs = function (CompanyRole $role): Company {
        $company = Company::factory()->create();
        $company->members()->attach($this->user, ['role' => $role->value]);
        app()->instance('current_company', $company);

        return $company;
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

$routes = [
    'opening-balances.index',
    'opening-balances.trial-balance',
    'opening-balances.receivables',
    'opening-balances.payables',
    'opening-balances.cheques',
    'opening-balances.deposits',
];

it('lets the owner reach every workspace page', function () use ($routes) {
    $company = ($this->companyAs)(CompanyRole::Owner);

    foreach ($routes as $route) {
        $this->get(route($route, ['company' => $company->slug]))->assertOk();
    }
});

it('refuses every non-owner role on every workspace page', function () use ($routes) {
    foreach ([CompanyRole::Admin, CompanyRole::Accountant, CompanyRole::Custom] as $role) {
        $company = ($this->companyAs)($role);

        foreach ($routes as $route) {
            $this->get(route($route, ['company' => $company->slug]))->assertForbidden();
        }

        $this->get(route('opening-balances.template', ['company' => $company->slug, 'step' => 'trial_balance']))
            ->assertForbidden();
    }
});

it('refuses a non-member mounting the component directly', function () {
    $victim = Company::factory()->create();

    Livewire::test('pages::opening-balances.index', ['company' => $victim])
        ->assertForbidden();
});

it('creates the workspace state with a default as-of date on first visit', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);

    expect(OpeningBalanceState::for($company))->toBeNull();

    Livewire::test('pages::opening-balances.index', ['company' => $company])->assertOk();

    $state = OpeningBalanceState::for($company);
    expect($state)->not->toBeNull();
    expect($state->as_of_date->toDateString())
        ->toBe(OpeningBalanceState::defaultAsOfDate($company)->toDateString());
});

it('saves and edits multiple rows without posting until explicit finalization', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);

    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $bank = Account::query()->where('code', '1000')->firstOrFail();

    $page = Livewire::test('pages::opening-balances.trial-balance', ['company' => $company])
        ->set('newAccountId', $bank->id)
        ->set('newDebit', '1,000.00')
        ->call('addRow')
        ->assertHasNoErrors();

    $state = OpeningBalanceState::for($company)->refresh();
    expect($state->rows()->count())->toBe(1);
    expect($state->journal_entry_id)->toBeNull();
    $stale = Livewire::test('pages::opening-balances.index', ['company' => $company]);
    $page->set('d.'.$bank->id, '750.00')
        ->set('newAccountId', Account::query()->where('code', '2700')->value('id'))
        ->set('newCredit', '750.00')->call('addRow');
    $stale->call('finalize')->assertHasErrors('finalize')->assertSee('Review the updated preview');
    expect(JournalEntry::query()->count())->toBe(0)->and($state->rows()->count())->toBe(2);
    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->assertSeeHtml('data-test="ob-projection"')
        ->call('finalize')->assertHasNoErrors()->assertDontSee('Un-finalize');
    $entry = JournalEntry::query()->sole();
    expect($entry->lines()->where('account_id', $bank->id)->first()->debit_cents)->toBe(75000);
    $page->set('d.'.$bank->id, '100.00')->call('removeRow', $bank->id);
    expect($state->rows()->where('account_id', $bank->id)->value('debit_cents'))->toBe(75000)
        ->and($entry->fresh()->totalDebitsCents())->toBe(75000);
});

it('saves a customer balance typed on the receivables grid', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    $page = Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('bal.'.$customer->id, '1,000.00');

    $sync = app(CustomerOpeningBalanceSync::class);
    expect($sync->currentFor($customer)['net'])->toBe(100000);
    $page->set('bal.'.$customer->id, '750');
    expect($sync->currentFor($customer)['net'])->toBe(75000);
    $page->set('bal.'.$customer->id, '-25.50');
    expect($sync->currentFor($customer)['net'])->toBe(-2550)
        ->and(Invoice::query()->count())->toBe(0)->and(CreditMemo::query()->count())->toBe(0);
});

it('names the opening document before the balance is typed', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        // Document number first — nothing exists to rename yet, so it is held.
        ->set('doc.'.$customer->id, 'INV 27/10020')
        ->assertSet('doc.'.$customer->id, 'INV 27/10020')
        // …then the balance, which creates the document under that number.
        ->set('bal.'.$customer->id, '1,000.00');

    expect(app(CustomerOpeningBalanceSync::class)->documentNumberFor($customer))->toBe('INV 27/10020')
        ->and(app(CustomerOpeningBalanceSync::class)->currentFor($customer)['net'])->toBe(100000)
        ->and(Invoice::query()->count())->toBe(0);
});

it('renumbers an opening document already on the receivables grid', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    $page = Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('bal.'.$customer->id, '500.00');

    $page->set('doc.'.$customer->id, 'INV 27/10020');
    expect(app(CustomerOpeningBalanceSync::class)->documentNumberFor($customer))->toBe('INV 27/10020')
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('does not auto-generate a colliding number for a company with imported invoices', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    // The back catalogue, imported so the newest row by id is not the highest.
    foreach (['INV 27/10052', 'INV 27/10020', 'INV 27/10019'] as $number) {
        Invoice::create([
            'contact_id' => Contact::factory()->customer()->create(['company_id' => $company->id])->id,
            'invoice_no' => $number,
            'invoice_date' => '2026-06-30',
            'due_date' => '2026-06-30',
            'status' => InvoiceStatus::Draft,
        ]);
    }

    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('bal.'.$customer->id, '100.00');

    foreach (['1100' => 10000, '3000' => -10000] as $code => $amount) {
        OpeningBalanceState::for($company)->rows()->create([
            'company_id' => $company->id, 'account_id' => Account::query()->where('code', $code)->value('id'),
            'debit_cents' => max(0, $amount), 'credit_cents' => max(0, -$amount),
        ]);
    }
    Livewire::test('pages::opening-balances.index', ['company' => $company])->call('finalize')->assertHasNoErrors();
    $invoice = Invoice::query()
        ->where('contact_id', $customer->id)
        ->where('is_opening_balance', true)
        ->firstOrFail();

    expect($invoice->invoice_no)->toBe('INV 27/10053');
});

it('refuses a document number another document already owns', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $first = Contact::factory()->customer()->create(['company_id' => $company->id]);
    $second = Contact::factory()->customer()->create(['company_id' => $company->id]);

    $page = Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('doc.'.$first->id, 'INV 27/10020')
        ->set('bal.'.$first->id, '100.00')
        ->set('bal.'.$second->id, '200.00');

    $page->set('doc.'.$second->id, 'INV 27/10020');
    expect(app(CustomerOpeningBalanceSync::class)->documentNumberFor($second))->toBeNull()
        ->and(app(CustomerOpeningBalanceSync::class)->documentNumberFor($first))->toBe('INV 27/10020');
});

it('names the opening bill before the balance is typed', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $vendor = Contact::factory()->vendor()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.payables', ['company' => $company])
        ->set('doc.'.$vendor->id, 'BILL-88213')
        ->set('bal.'.$vendor->id, '425.00');

    expect(app(VendorOpeningBalanceSync::class)->documentNumberFor($vendor))->toBe('BILL-88213');
});

it('imports opening customer balances with their document numbers', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Acme Landscaping']);

    $csv = "customer_display_name,document_no,balance\nAcme Landscaping,INV 27/10020,1250.00\n";

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('ar.csv', $csv))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->call('runImport');

    expect(OpeningBalanceState::for($company)->details()->sole()->document_no)->toBe('INV 27/10020');
});

it('still imports opening customer balances without the optional column', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Acme Landscaping']);

    $csv = "customer_display_name,balance\nAcme Landscaping,1250.00\n";

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('ar.csv', $csv))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->call('runImport');

    expect(OpeningBalanceState::for($company)->details()->sole()->amount_cents)->toBe(125000);
});

it('saves a vendor balance typed on the payables grid', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $vendor = Contact::factory()->vendor()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.payables', ['company' => $company])
        ->set('bal.'.$vendor->id, '425.00');

    expect(app(VendorOpeningBalanceSync::class)->currentFor($vendor)['net'])->toBe(42500);
});

it('imports a trial balance CSV through the page and applies it', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    $csv = "account_code,debit,credit\n1000,1250.00,\n1300,180.00,\n2700,,1430.00\n";

    Livewire::test('pages::opening-balances.trial-balance', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('tb.csv', $csv))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->call('runImport');

    $state = OpeningBalanceState::for($company)->refresh();
    expect($state->rows()->count())->toBe(3);
    expect($state->journal_entry_id)->toBeNull()->and(JournalEntry::query()->count())->toBe(0);
    Livewire::test('pages::opening-balances.index', ['company' => $company])->call('finalize')->assertHasNoErrors();
    $state->refresh();
    expect($state->journal_entry_id)->not->toBeNull();

    $entry = JournalEntry::withoutGlobalScopes()->find($state->journal_entry_id);
    expect($entry->totalDebitsCents())->toBe(143000);
    expect($entry->isBalanced())->toBeTrue();
});

it('streams a CSV template for every workspace step', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);

    foreach (['trial_balance', 'customer_balances', 'vendor_balances', 'outstanding_cheques', 'deposits_in_transit', 'inventory', 'fixed_assets'] as $step) {
        $this->get(route('opening-balances.template', ['company' => $company->slug, 'step' => $step]))
            ->assertOk();
    }

    $this->get(route('opening-balances.template', ['company' => $company->slug, 'step' => 'nope']))
        ->assertNotFound();
});

it('shows the sidebar item to owners only', function () {
    $owned = ($this->companyAs)(CompanyRole::Owner);
    $keys = array_keys(SidebarNavCatalog::flattenKeys($owned, $this->user));
    expect($keys)->toContain('accounting.opening_balances');

    $accountantCompany = ($this->companyAs)(CompanyRole::Accountant);
    $keys = array_keys(SidebarNavCatalog::flattenKeys($accountantCompany, $this->user));
    expect($keys)->not->toContain('accounting.opening_balances');
});

it('rejects an empty draft without setting the lock', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('finalize')->assertHasErrors('finalize');
    expect(OpeningBalanceState::for($company)->isFinalized())->toBeFalse()
        ->and($company->fresh()->lock_date)->toBeNull();
});

it('rejects stale imports and date changes in legacy workspaces', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    $state = OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $file = UploadedFile::fake()->createWithContent('tb.csv', "account_code,debit,credit\n1000,100,\n2700,,100\n");
    $page = Livewire::test('pages::opening-balances.trial-balance', ['company' => $company])
        ->set('importFile', $file)->call('previewImport');
    $state->update(['applied_at' => now()]);
    $page->call('runImport')->assertSeeHtml('data-test="ob-legacy-banner"');
    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->set('asOfDate', '2026-07-31')->call('saveAsOf')->assertDontSeeHtml('data-test="ob-finalize"');
    expect($state->rows()->count())->toBe(0)
        ->and($state->fresh()->asOf()->toDateString())->toBe('2026-06-30')
        ->and(JournalEntry::query()->count())->toBe(0);
});
