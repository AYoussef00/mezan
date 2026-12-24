<?php

use App\Actions\Accounting\DeleteAccount;
use App\Actions\Accounting\MergeAccounts;
use App\Actions\Accounting\PostAccountOpeningBalance;
use App\Actions\Accounting\SaveAccount;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CashFlowActivity;
use App\Enums\JurisdictionCapability;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Concerns\HoldsEditLock;
use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\CustomAccountType;
use App\Models\TaxCode;
use App\Rules\MoneyString;
use App\Rules\ValidAccountParent;
use App\Services\Migration\Importers\ChartOfAccountsImporter;
use App\Services\Reporting\ReportCalculator;
use App\Support\Accounting\TreeCode;
use App\Support\Gifi\GifiCatalog;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Chart of Accounts')] class extends Component {
    use HoldsEditLock;
    use WithFileUploads;

    /** The subtype a new account of each type starts as. */
    private const DEFAULT_SUBTYPES = [
        'asset' => AccountSubtype::CurrentAsset,
        'liability' => AccountSubtype::CurrentLiability,
        'equity' => AccountSubtype::Equity,
        'income' => AccountSubtype::Income,
        'expense' => AccountSubtype::Expense,
    ];

    /** The first digit of a top-level account code, by type. */
    private const ROOT_CODE_SEEDS = [
        'asset' => '1',
        'liability' => '2',
        'equity' => '3',
        'income' => '4',
        'expense' => '5',
    ];

    /** SaveAccount error keys → the form fields they belong to. */
    private const SAVE_ERROR_FIELDS = [
        'is_group' => 'form_is_group',
        'default_cost_center_id' => 'form_default_cost_center_id',
        'parent_id' => 'form_parent_id',
    ];

    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public bool $showInactive = false;

    public bool $showCustomTypeModal = false;

    public ?int $editingCustomTypeId = null;

    public string $customTypeName = '';

    public string $customTypeBaseType = 'expense';

    /** The account selected in the tree and loaded in the form; null while the form holds a new account. */
    public ?int $editingId = null;

    /** The account-type branch last picked in the tree; a new top-level account starts in it. */
    public ?string $selectedType = null;

    public string $form_code = '';

    /** The code the form suggested; it follows the parent and type until the user types their own. */
    public string $suggestedCode = '';

    public string $form_name = '';

    public string $form_type = '';

    public string $form_subtype = '';

    public ?int $form_parent_id = null;

    public bool $form_is_group = false;

    public bool $form_requires_cost_center = false;

    public ?int $form_default_cost_center_id = null;

    public bool $form_is_frozen = false;

    public string $form_description = '';

    public ?string $form_cash_flow_activity = null;

    public ?string $form_gifi_code = null;

    public ?int $form_default_tax_code_id = null;

    public ?string $form_currency_code = null;

    public bool $form_is_active = true;

    public bool $form_use_in_transfers = false;

    public bool $form_use_for_expenses = false;

    public string $form_opening_balance = '';

    public string $form_opening_balance_as_of = '';

    /** Locked: only openMerge() sets it, after checking the record is this organization's. */
    #[Locked]
    public ?int $mergingId = null;

    public ?int $mergeTargetId = null;

    public bool $mergeConfirmed = false;

    /** Uploaded CSV for the "Import accounts" flow. */
    public mixed $importFile = null;

    /** @var ?list<array<string, mixed>> Dry-run preview rows; null until the file is previewed. */
    public ?array $importPreviewRows = null;

    /** @var list<array{row:int, message:string}> */
    public array $importErrors = [];

    /** @var array<string, mixed> */
    public array $importSummary = [];

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->form_opening_balance_as_of = $company->currentDateTime()->toDateString();
    }

    /**
     * A blank form for a new account, with nothing pre-filled.
     */
    public function openCreate(): void
    {
        $this->releaseEditLock();
        $this->resetForm();
        $this->editingId = null;
        $this->form_opening_balance_as_of = $this->company->currentDateTime()->toDateString();
    }

    /**
     * "New" in the toolbar: a sub-account of the selected main account, a
     * sibling of the selected sub-account, or a top-level account in the
     * selected type branch — with its type and next code already filled in.
     */
    public function addNew(): void
    {
        $selected = $this->editingId !== null ? Account::find($this->editingId) : null;
        $type = $this->resolveAccountType($this->selectedType);
        $customTypeId = $this->parseCustomTypeId($this->selectedType);

        if ($selected !== null) {
            $parent = ($selected->is_group || $selected->children()->exists()) ? $selected : $selected->parent;
            $this->startNew($parent, $parent?->subtype ?? $selected->subtype, $parent?->custom_account_type_id ?? $selected->custom_account_type_id);

            return;
        }

        $this->startNew(null, $type !== null ? self::DEFAULT_SUBTYPES[$type->value] : null, $customTypeId);
    }

    /**
     * "Add sub-account" on a main account.
     */
    public function addChild(int $parentId): void
    {
        $parent = Account::findOrFail($parentId);

        $this->startNew($parent, $parent->subtype, $parent->custom_account_type_id);
    }

    private function startNew(?Account $parent, ?AccountSubtype $subtype, ?int $customTypeId = null): void
    {
        $this->openCreate();

        if ($subtype === null) {
            return;
        }

        $this->form_parent_id = $parent?->id;
        $this->form_subtype = $subtype->value;
        $this->form_type = $customTypeId !== null ? 'custom:'.$customTypeId : $subtype->type()->value;
        $this->selectedType = $this->form_type;
        $this->suggestedCode = $this->form_code = $this->nextCode($parent, $subtype->type());
    }

    public function selectType(string $type): void
    {
        $resolved = $this->resolveAccountType($type);
        abort_if($resolved === null, 404);

        $this->openCreate();
        $this->selectedType = $type;
    }

    public function openCreateCustomType(): void
    {
        $this->resetErrorBag();
        $this->editingCustomTypeId = null;
        $this->customTypeName = '';
        $this->customTypeBaseType = 'expense';
        $this->showCustomTypeModal = true;
    }

    public function openEditCustomType(int $id): void
    {
        $customType = CustomAccountType::findOrFail($id);
        $this->resetErrorBag();
        $this->editingCustomTypeId = $customType->id;
        $this->customTypeName = $customType->name;
        $this->customTypeBaseType = $customType->base_type->value;
        $this->showCustomTypeModal = true;
    }

    public function saveCustomType(): void
    {
        $uniqueName = Rule::unique('custom_account_types', 'name')
            ->where('company_id', $this->company->id);

        if ($this->editingCustomTypeId !== null) {
            $uniqueName->ignore($this->editingCustomTypeId);
        }

        $validated = $this->validate([
            'customTypeName' => ['required', 'string', 'max:120', $uniqueName],
            'customTypeBaseType' => ['required', 'string', Rule::enum(AccountType::class)],
        ]);

        if ($this->editingCustomTypeId !== null) {
            $customType = CustomAccountType::findOrFail($this->editingCustomTypeId);
            $customType->update([
                'name' => trim($validated['customTypeName']),
                'base_type' => $validated['customTypeBaseType'],
            ]);
            Flux::toast(variant: 'success', text: __('Account type updated.'));
        } else {
            $customType = CustomAccountType::create([
                'name' => trim($validated['customTypeName']),
                'base_type' => $validated['customTypeBaseType'],
                'sort_order' => (int) CustomAccountType::max('sort_order') + 1,
            ]);
            $this->selectedType = 'custom:'.$customType->id;
            Flux::toast(variant: 'success', text: __('Account type added.'));
        }

        unset($this->customTypes, $this->tree);
        $this->showCustomTypeModal = false;
    }

    public function deleteCustomType(int $id): void
    {
        $customType = CustomAccountType::findOrFail($id);

        if ($customType->accounts()->exists()) {
            Flux::toast(variant: 'danger', text: __('Move or delete the accounts under this type first.'));

            return;
        }

        $customType->delete();

        if ($this->selectedType === 'custom:'.$id) {
            $this->selectedType = null;
        }
        if ($this->form_type === 'custom:'.$id) {
            $this->form_type = '';
        }

        unset($this->customTypes, $this->tree);
        Flux::toast(variant: 'success', text: __('Account type deleted.'));
    }

    private function parseCustomTypeId(?string $value): ?int
    {
        if ($value === null || ! str_starts_with($value, 'custom:')) {
            return null;
        }

        $id = (int) substr($value, 7);

        return $id > 0 ? $id : null;
    }

    private function resolveAccountType(?string $value): ?AccountType
    {
        if ($value === null || $value === '') {
            return null;
        }

        $builtIn = AccountType::tryFrom($value);
        if ($builtIn !== null) {
            return $builtIn;
        }

        $customId = $this->parseCustomTypeId($value);

        return $customId !== null
            ? $this->customTypes->firstWhere('id', $customId)?->base_type
            : null;
    }

    public function openEdit(int $id): void
    {
        $account = Account::findOrFail($id);

        if (! $this->acquireEditLock($account, reopen: 'openEdit', reopenArgs: [$id])) {
            return;
        }

        $this->loadAccount($account);
    }

    private function loadAccount(Account $account): void
    {
        $this->resetErrorBag();
        $this->editingId = $account->id;
        $typeKey = $account->custom_account_type_id !== null
            ? 'custom:'.$account->custom_account_type_id
            : $account->type->value;
        $this->selectedType = $typeKey;
        $this->form_code = $account->code;
        $this->suggestedCode = '';
        $this->form_name = $account->name;
        $this->form_type = $typeKey;
        $this->form_subtype = $account->subtype->value;
        $this->form_parent_id = $account->parent_id;
        $this->form_is_group = (bool) $account->is_group;
        $this->form_requires_cost_center = (bool) $account->requires_cost_center;
        $this->form_default_cost_center_id = $account->default_cost_center_id;
        $this->form_is_frozen = (bool) $account->is_frozen;
        $this->form_description = $account->description ?? '';
        $this->form_cash_flow_activity = $account->cash_flow_activity?->value;
        $this->form_gifi_code = $account->gifi_code;
        $this->form_default_tax_code_id = $account->default_tax_code_id;
        $this->form_currency_code = $account->currency_code;
        $this->form_is_active = $account->is_active;
        $this->form_use_in_transfers = (bool) $account->use_in_transfers;
        $this->form_use_for_expenses = (bool) $account->use_for_expenses;
        $this->form_opening_balance = '';
        $this->form_opening_balance_as_of = '';
    }

    public function updatedFormType(): void
    {
        $type = $this->resolveAccountType($this->form_type);

        if ($type === null || AccountSubtype::tryFrom($this->form_subtype)?->type() === $type) {
            return;
        }

        $this->form_subtype = self::DEFAULT_SUBTYPES[$type->value]->value;
        $this->updatedFormSubtype();
    }

    public function updatedFormSubtype(): void
    {
        // A parent must match the (new) account type; drop a now-mismatched parent.
        $type = AccountSubtype::tryFrom($this->form_subtype)?->type();
        if ($this->resolveAccountType($this->form_type) !== $type) {
            $this->form_type = $type?->value ?? '';
        }

        if ($this->form_parent_id !== null && $type !== null) {
            $parentType = Account::find($this->form_parent_id)?->type;
            if ($parentType !== $type) {
                $this->form_parent_id = null;
            }
        }

        // The currency field only applies to Bank / Credit Card accounts.
        if (! in_array(AccountSubtype::tryFrom($this->form_subtype), [AccountSubtype::Bank, AccountSubtype::CreditCard], true)) {
            $this->form_currency_code = null;
        }

        // The default tax code only applies to Income / Expense accounts.
        if (! in_array($type, [AccountType::Income, AccountType::Expense], true)) {
            $this->form_default_tax_code_id = null;
        }

        $this->refreshSuggestedCode();
    }

    public function updatedFormParentId(): void
    {
        $this->refreshSuggestedCode();
    }

    public function updatedFormIsGroup(): void
    {
        // A main account only rolls up its sub-accounts, so it takes no cost center.
        if ($this->form_is_group) {
            $this->form_requires_cost_center = false;
            $this->form_default_cost_center_id = null;
        }
    }

    /**
     * While a new account still shows the suggested code, keep it in step
     * with the chosen parent and type.
     */
    private function refreshSuggestedCode(): void
    {
        $type = $this->resolveAccountType($this->form_type);

        if ($this->editingId !== null || $type === null || $this->form_code !== $this->suggestedCode) {
            return;
        }

        $parent = $this->form_parent_id !== null ? Account::find($this->form_parent_id) : null;
        $this->suggestedCode = $this->form_code = $this->nextCode($parent, $type);
    }

    private function nextCode(?Account $parent, AccountType $type): string
    {
        $siblings = Account::withTrashed()
            ->where('parent_id', $parent?->id)
            ->when($parent === null, fn ($q) => $q->where('type', $type->value))
            ->pluck('code')
            ->map(fn ($code) => (string) $code)
            ->all();

        return TreeCode::next(
            $parent?->code,
            $siblings,
            fn (string $code) => Account::withTrashed()->where('code', $code)->exists(),
            self::ROOT_CODE_SEEDS[$type->value],
        );
    }

    public function save(): void
    {
        if ($this->editingId !== null && ! $this->ensureEditLockForSave(Account::class, $this->editingId)) {
            return;
        }

        $editing = $this->editingId
            ? $this->company->accounts()->findOrFail($this->editingId)
            : null;

        $uniqueCode = Rule::unique('accounts', 'code')
            ->where('company_id', $this->company->id)
            ->whereNull('deleted_at');

        if ($editing) {
            $uniqueCode->ignore($editing->id);
        }

        $validated = $this->validate([
            'form_code' => ['required', 'string', 'max:20', $uniqueCode],
            'form_name' => ['required', 'string', 'max:255'],
            'form_subtype' => ['required', 'string', Rule::enum(AccountSubtype::class)],
            'form_parent_id' => [
                'nullable', 'integer',
                Rule::exists('accounts', 'id')->where('company_id', $this->company->id),
                new ValidAccountParent($this->company->id, $this->form_subtype, $this->editingId),
            ],
            'form_is_group' => ['boolean'],
            'form_requires_cost_center' => ['boolean'],
            'form_default_cost_center_id' => [
                'nullable', 'integer',
                Rule::exists('cost_centers', 'id')->where('company_id', $this->company->id)->whereNull('deleted_at'),
                Rule::requiredIf(fn () => $this->form_requires_cost_center && ! $this->form_is_group),
            ],
            'form_is_frozen' => ['boolean'],
            'form_description' => ['nullable', 'string'],
            'form_cash_flow_activity' => ['nullable', Rule::enum(CashFlowActivity::class)],
            'form_gifi_code' => ['nullable', Rule::in(GifiCatalog::codes())],
            'form_default_tax_code_id' => [
                'nullable', 'integer',
                Rule::exists('tax_codes', 'id')->where('company_id', $this->company->id),
            ],
            'form_currency_code' => ['nullable', 'string', Rule::in($this->currencyOptions->all())],
            'form_is_active' => ['boolean'],
            'form_use_in_transfers' => ['boolean'],
            'form_use_for_expenses' => ['boolean'],
            'form_opening_balance' => [
                'nullable', 'string', new MoneyString,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (Money::tryFromString((string) $value)?->isNegative()) {
                        $fail(__('The opening balance must be zero or a positive amount; use a journal entry for contra balances.'));
                    }
                },
            ],
            'form_opening_balance_as_of' => ['nullable', 'date', 'required_with:form_opening_balance'],
        ], [
            'form_default_cost_center_id.required' => __('Choose a default cost center for an account that requires one.'),
        ]);

        // Opening balance only applies on create, for eligible balance-sheet
        // subtypes, in home currency. Blank or zero means "no opening entry".
        $openingCents = (! $editing && $this->showOpeningBalanceFields)
            ? (Money::tryFromString((string) $validated['form_opening_balance'])?->cents ?? 0)
            : 0;

        try {
            // One transaction: if the opening-balance post is rejected (locked
            // period, missing OBE account), the account creation rolls back too.
            $account = DB::transaction(function () use ($validated, $editing, $openingCents): Account {
                $account = app(SaveAccount::class)->handle([
                    'code' => $validated['form_code'],
                    'name' => $validated['form_name'],
                    'subtype' => $validated['form_subtype'],
                    'custom_account_type_id' => $this->parseCustomTypeId($this->form_type),
                    'parent_id' => $validated['form_parent_id'] ?: null,
                    'is_group' => $validated['form_is_group'],
                    'requires_cost_center' => $validated['form_requires_cost_center'],
                    'default_cost_center_id' => $validated['form_default_cost_center_id'] ?: null,
                    'is_frozen' => $validated['form_is_frozen'],
                    'description' => $validated['form_description'] ?: null,
                    'cash_flow_activity' => $validated['form_cash_flow_activity'] ?: null,
                    // The default tax code only applies to Income / Expense accounts.
                    'default_tax_code_id' => $this->showDefaultTaxCodeField
                        ? ($validated['form_default_tax_code_id'] ?: null)
                        : null,
                    ...($this->company->supports(JurisdictionCapability::GifiCodeMapping) ? ['gifi_code' => $validated['form_gifi_code'] ?: null] : []),
                    ...($this->company->isMulticurrencyEnabled() ? ['currency_code' => $validated['form_currency_code'] ?: null] : []),
                    'is_active' => $validated['form_is_active'],
                    'use_in_transfers' => $validated['form_use_in_transfers'],
                    'use_for_expenses' => $validated['form_use_for_expenses'],
                ], $editing);

                if ($openingCents > 0) {
                    app(PostAccountOpeningBalance::class)->handle(
                        $account,
                        $openingCents,
                        $validated['form_opening_balance_as_of'],
                    );
                }

                return $account;
            });
        } catch (PeriodLockedException $e) {
            $this->addError('form_opening_balance_as_of', $e->clientSafeMessage());

            return;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(self::SAVE_ERROR_FIELDS[$key] ?? 'form_opening_balance', $messages[0] ?? '');
            }

            return;
        }

        $this->completeEditLockSave();
        $this->loadAccount($account->fresh());
        $this->forgetTree();

        Flux::toast(variant: 'success', text: __('Account saved.'));
    }

    /**
     * Delete the selected account. Only an account with no transactions and no
     * sub-accounts can go; anything else is deactivated or frozen instead.
     */
    public function deleteAccount(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $account = Account::findOrFail($this->editingId);
        abort_unless($account->company_id === $this->company->id, 403);

        try {
            if (! $this->guardEditLockedWrite($account, fn () => app(DeleteAccount::class)->handle($account))) {
                return;
            }
        } catch (ValidationException $e) {
            Flux::toast(variant: 'danger', text: collect($e->errors())->flatten()->first());

            return;
        }

        $this->openCreate();
        $this->selectedType = $account->type->value;
        $this->forgetTree();

        Flux::toast(variant: 'success', text: __('Account deleted.'));
    }

    public function openImport(): void
    {
        $this->resetImport();
        Flux::modal('account-import')->show();
    }

    /** Re-previewing is required whenever the chosen file changes. */
    public function updatedImportFile(): void
    {
        $this->importPreviewRows = null;
        $this->importErrors = [];
        $this->importSummary = [];
    }

    public function previewImport(): void
    {
        $this->validate($this->importRules());

        $this->applyImportResult(
            app(ChartOfAccountsImporter::class)->previewForCompany($this->importFile->getRealPath(), $this->company),
        );
    }

    public function runImport(): void
    {
        $this->validate($this->importRules());

        $importer = app(ChartOfAccountsImporter::class);

        // Re-validate the file before writing and refuse a partial import: if any
        // row is invalid we surface the errors and create nothing.
        $preview = $importer->previewForCompany($this->importFile->getRealPath(), $this->company);

        if ($preview->hasErrors()) {
            $this->applyImportResult($preview);
            Flux::toast(variant: 'danger', text: __('Fix the errors below before importing.'));

            return;
        }

        $result = $importer->commitForCompany($this->importFile->getRealPath(), $this->company);
        $this->applyImportResult($result);

        // The commit runs in one transaction: any failure rolls back every row, so
        // a result with errors means nothing was saved — don't claim success.
        if ($result->hasErrors()) {
            Flux::toast(variant: 'danger', text: __('Import failed — no accounts were saved. See the errors below.'));

            return;
        }

        Flux::modal('account-import')->close();
        $this->resetImport();
        $this->forgetTree();

        Flux::toast(variant: 'success', text: trans_choice('{0}No new accounts to import.|{1}:count account imported.|[2,*]:count accounts imported.', $result->summary['created'] ?? 0, ['count' => $result->summary['created'] ?? 0]));
    }

    private function applyImportResult(\App\Services\Migration\ImportResult $result): void
    {
        $this->importPreviewRows = $result->previewRows;
        $this->importErrors = $result->errors;
        $this->importSummary = $result->summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function importRules(): array
    {
        return [
            'importFile' => ['required', 'file', \Illuminate\Validation\Rules\File::types(['csv', 'txt'])->max(2048)],
        ];
    }

    private function resetImport(): void
    {
        $this->reset(['importFile', 'importPreviewRows', 'importErrors', 'importSummary']);
    }

    public function toggleActive(int $id): void
    {
        $account = Account::findOrFail($id);
        abort_unless($account->company_id === $this->company->id, 403);

        if (! $this->guardEditLockedWrite($account, fn () => $account->update(['is_active' => ! $account->is_active]))) {
            return;
        }

        if ($this->editingId === $account->id) {
            $this->form_is_active = $account->is_active;
        }

        $this->forgetTree();

        Flux::toast(variant: 'success', text: $account->is_active ? __('Account activated.') : __('Account deactivated.'));
    }

    public function openMerge(int $id): void
    {
        $account = Account::findOrFail($id);
        abort_unless($account->company_id === $this->company->id, 403);
        abort_if($account->is_system, 403);

        $this->reset(['mergeTargetId', 'mergeConfirmed']);
        $this->resetErrorBag(['mergeTargetId', 'mergeConfirmed']);
        $this->mergingId = $account->id;
        unset($this->mergeTargets, $this->mergeSummary);

        Flux::modal('account-merge')->show();
    }

    public function merge(): void
    {
        $this->validate([
            'mergingId' => ['required', 'integer'],
            'mergeTargetId' => ['required', 'integer'],
            'mergeConfirmed' => ['accepted'],
        ], [
            'mergeTargetId.required' => __('Choose the account to merge into.'),
            'mergeConfirmed.accepted' => __('Please confirm you understand the merge cannot be undone.'),
        ]);

        $loser = Account::findOrFail($this->mergingId);
        abort_unless($loser->company_id === $this->company->id, 403);
        $survivor = Account::findOrFail((int) $this->mergeTargetId);

        try {
            $merged = $this->guardEditLockedWrites([$loser, $survivor], fn () => app(MergeAccounts::class)->handle($loser, $survivor));
        } catch (ValidationException $e) {
            $this->addError('mergeTargetId', collect($e->errors())->flatten()->first());

            return;
        }

        if (! $merged) {
            return;
        }

        Flux::modal('account-merge')->close();
        $this->reset(['mergingId', 'mergeTargetId', 'mergeConfirmed']);

        if ($this->editingId === $loser->id) {
            $this->openCreate();
        }

        $this->forgetTree();

        Flux::toast(variant: 'success', text: __('Accounts merged.'));
    }

    /**
     * Eligible surviving accounts for the pending merge: active, same subtype
     * and currency as the account being merged away, excluding itself and its
     * descendants (a sub-account cannot absorb its own ancestor).
     *
     * @return \Illuminate\Support\Collection<int, array{value: int, label: string}>
     */
    #[Computed]
    public function mergeTargets()
    {
        $merging = $this->mergingAccount();

        if (! $merging) {
            return collect();
        }

        $excluded = $this->descendantIds($merging->id);
        $excluded[] = $merging->id;

        return Account::query()
            ->where('is_active', true)
            ->where('subtype', $merging->subtype->value)
            ->where('currency_code', $merging->currency_code)
            ->whereNotIn('id', $excluded)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (Account $a) => ['value' => $a->id, 'label' => "{$a->code} — {$a->displayName()}"]);
    }

    /**
     * A short, human summary of what moves if the pending merge proceeds.
     */
    #[Computed]
    public function mergeSummary(): string
    {
        $merging = $this->mergingAccount();

        if (! $merging) {
            return '';
        }

        // Raw counts see every organization's rows, and the line tables carry no
        // company_id, so they key on the account resolved through this one.
        $journalLines = DB::table('journal_lines')->where('account_id', $merging->id)->count();
        $itemDefaults = DB::table('items')->where('company_id', $this->company->id)->where(function ($q) use ($merging) {
            $q->where('income_account_id', $merging->id)
                ->orWhere('expense_account_id', $merging->id)
                ->orWhere('inventory_asset_account_id', $merging->id)
                ->orWhere('cogs_account_id', $merging->id);
        })->count();
        $recurringLines = DB::table('recurring_document_lines')->where('account_id', $merging->id)->count()
            + DB::table('recurring_journal_entry_lines')->where('account_id', $merging->id)->count();

        return __(':lines journal line(s), :items item default(s), and :recurring recurring template line(s) will move to the account you choose.', [
            'lines' => number_format($journalLines),
            'items' => number_format($itemDefaults),
            'recurring' => number_format($recurringLines),
        ]);
    }

    /**
     * The account the open merge dialog is for, when it is this organization's.
     */
    private function mergingAccount(): ?Account
    {
        return $this->mergingId === null
            ? null
            : Account::query()->whereBelongsTo($this->company)->find($this->mergingId);
    }

    /**
     * All descendant account ids of the given account (children, grandchildren, …).
     *
     * @return array<int, int>
     */
    private function descendantIds(int $rootId): array
    {
        $byParent = $this->allAccounts
            ->whereNotNull('parent_id')
            ->groupBy('parent_id');

        $ids = [];
        $queue = [$rootId];

        while ($queue !== []) {
            $parentId = array_shift($queue);

            foreach ($byParent->get($parentId, collect()) as $child) {
                $ids[] = (int) $child->id;
                $queue[] = (int) $child->id;
            }
        }

        return $ids;
    }

    private function forgetTree(): void
    {
        unset($this->allAccounts, $this->tree, $this->openIds, $this->selectedAccount, $this->selectedBalance, $this->parentOptions, $this->duplicateNameWarning);
    }

    /**
     * All accounts for this company, fetched once per request and shared by
     * tree(), openIds(), parentOptions(), descendantIds(), and duplicateNameWarning().
     *
     * @return \Illuminate\Support\Collection<int, Account>
     */
    #[Computed]
    public function customTypes()
    {
        return CustomAccountType::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function allAccounts()
    {
        return Account::query()
            ->orderBy('code')
            ->get(['id', 'parent_id', 'code', 'name', 'type', 'custom_account_type_id', 'is_group', 'is_active', 'is_frozen']);
    }

    /**
     * The chart as a tree under one root per account type. Accounts whose
     * parent is hidden (inactive) surface at the top of their type. While
     * searching, only matches and the main accounts above them are kept.
     *
     * @return list<array{type: string, label: string, isCustom: bool, customId: ?int, children: list<array<string, mixed>>}>
     */
    #[Computed]
    public function tree(): array
    {
        $accounts = $this->showInactive
            ? $this->allAccounts
            : $this->allAccounts->where('is_active', true)->values();

        $byId = $accounts->keyBy('id');
        $byParent = $accounts->groupBy(function (Account $a) use ($byId): int|string {
            if ($a->parent_id !== null && $byId->has($a->parent_id)) {
                return $a->parent_id;
            }

            return $a->custom_account_type_id !== null
                ? 'custom:'.$a->custom_account_type_id
                : 'type:'.$a->type->value;
        });

        $visible = null;
        $needle = mb_strtolower(trim($this->search));

        if ($needle !== '') {
            $visible = [];

            foreach ($accounts as $account) {
                $matches = str_contains(mb_strtolower((string) $account->code), $needle)
                    || str_contains(mb_strtolower($account->name), $needle)
                    || str_contains(mb_strtolower($account->displayName()), $needle);

                for ($node = $matches ? $account : null; $node !== null && ! isset($visible[$node->id]); $node = $byId->get($node->parent_id)) {
                    $visible[$node->id] = true;
                }
            }
        }

        $build = function (int|string $key) use (&$build, $byParent, $visible): array {
            return $byParent->get($key, collect())
                ->filter(fn (Account $a) => $visible === null || isset($visible[$a->id]))
                ->map(function (Account $a) use ($build, $byParent) {
                    return [
                        'id' => $a->id,
                        'code' => (string) $a->code,
                        'name' => $a->displayName(),
                        'group' => $a->is_group || $byParent->has($a->id),
                        'inactive' => ! $a->is_active,
                        'frozen' => (bool) $a->is_frozen,
                        'children' => $build($a->id),
                    ];
                })
                ->values()
                ->all();
        };

        $builtInRoots = collect(AccountType::cases())
            ->map(fn (AccountType $type) => [
                'type' => $type->value,
                'label' => $this->typeHeading($type),
                'isCustom' => false,
                'customId' => null,
                'children' => $build('type:'.$type->value),
            ]);

        $customRoots = $this->customTypes
            ->map(fn (CustomAccountType $customType) => [
                'type' => 'custom:'.$customType->id,
                'label' => $customType->name,
                'isCustom' => true,
                'customId' => $customType->id,
                'children' => $build('custom:'.$customType->id),
            ]);

        return $builtInRoots
            ->concat($customRoots)
            ->filter(fn (array $root) => $visible === null || $root['children'] !== [])
            ->values()
            ->all();
    }

    /**
     * Ids of the branches that start expanded: everything while searching,
     * otherwise the path down to the selected account.
     *
     * @return array<int, true>
     */
    #[Computed]
    public function openIds(): array
    {
        if (trim($this->search) !== '') {
            return $this->allAccounts->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        }

        if ($this->editingId === null) {
            return [];
        }

        $byId = $this->allAccounts->keyBy('id');
        $open = [];
        $id = $byId->get($this->editingId)?->parent_id;

        while ($id !== null && ! isset($open[$id])) {
            $open[(int) $id] = true;
            $id = $byId->get($id)?->parent_id;
        }

        return $open;
    }

    public function typeHeading(AccountType $type): string
    {
        return match ($type) {
            AccountType::Asset => __('Assets'),
            AccountType::Liability => __('Liabilities'),
            AccountType::Equity => __('Equity'),
            AccountType::Income => __('Income'),
            AccountType::Expense => __('Expenses'),
        };
    }

    #[Computed]
    public function selectedAccount(): ?Account
    {
        return $this->editingId !== null
            ? Account::query()->with(['parent', 'defaultCostCenter'])->withCount('children')->withExists('journalLines')->find($this->editingId)
            : null;
    }

    /**
     * The selected account's balance and, for a main account, the total
     * including every sub-account. Balance-sheet accounts carry forward
     * cumulatively; income and expense accounts show only the current fiscal
     * year's activity.
     *
     * @return array{own: int, total: ?int}|null
     */
    #[Computed]
    public function selectedBalance(): ?array
    {
        $account = $this->selectedAccount;

        if ($account === null) {
            return null;
        }

        $calculator = app(ReportCalculator::class);
        $asOf = $this->company->currentDateTime();
        $own = $calculator->reportingBalanceAsOf($this->company, $account, $asOf);

        if ($account->children_count === 0) {
            return ['own' => $own, 'total' => null];
        }

        $descendants = $this->descendantIds($account->id);

        if ($descendants === []) {
            return ['own' => $own, 'total' => null];
        }

        $total = $own + Account::query()
            ->whereIn('id', $descendants)
            ->get()
            ->sum(fn (Account $a) => $calculator->reportingBalanceAsOf($this->company, $a, $asOf));

        return ['own' => $own, 'total' => $total];
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{value: int|string, label: string}>
     */
    #[Computed]
    public function parentOptions()
    {
        // A sub-account must roll up under a parent of the same account type, so
        // the list is scoped to the chosen type (an Expense can't nest under a Bank).
        $type = AccountSubtype::tryFrom($this->form_subtype)?->type();

        return $this->allAccounts
            ->when($this->editingId, fn ($c) => $c->where('id', '!=', $this->editingId))
            ->when($type !== null, fn ($c) => $c->where('type', $type))
            ->map(fn (Account $a) => ['value' => $a->id, 'label' => "{$a->code} — {$a->displayName()}"])
            ->values();
    }

    /**
     * Active non-group cost centers, plus the one already on the account.
     *
     * @return \Illuminate\Support\Collection<int, CostCenter>
     */
    #[Computed]
    public function costCenterOptions()
    {
        return CostCenter::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('is_active', true)->where('is_group', false))
                ->when($this->form_default_cost_center_id, fn ($q, $id) => $q->orWhere('id', $id)))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    /**
     * Foreign currency codes the company has enabled (empty when multi-currency
     * is off), for the optional Bank / Credit Card denomination select.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    #[Computed]
    public function currencyOptions()
    {
        if (! $this->company->isMulticurrencyEnabled()) {
            return collect();
        }

        return $this->company->currencies()
            ->where('is_home', false)
            ->where('is_active', true)
            ->orderBy('currency_code')
            ->pluck('currency_code')
            ->map(fn ($c) => mb_strtoupper((string) $c));
    }

    /**
     * "Use to pay expenses" only shows for a non-system current, long-term,
     * or other liability — bank and credit card are always offered.
     */
    #[Computed]
    public function showUseForExpensesField(): bool
    {
        return (AccountSubtype::tryFrom($this->form_subtype)?->canOptIntoExpensePayments() ?? false)
            && ! $this->isSystemBeingEdited();
    }

    /**
     * The default tax code select only shows for Income / Expense accounts.
     */
    #[Computed]
    public function showDefaultTaxCodeField(): bool
    {
        return in_array(
            AccountSubtype::tryFrom($this->form_subtype)?->type(),
            [AccountType::Income, AccountType::Expense],
            true,
        );
    }

    /**
     * Active tax codes eligible as this account's default, filtered by the
     * chosen type: Income accounts take sales-applicable codes, Expense
     * accounts purchase-applicable ones.
     *
     * @return \Illuminate\Support\Collection<int, TaxCode>
     */
    #[Computed]
    public function taxCodeOptions()
    {
        $type = AccountSubtype::tryFrom($this->form_subtype)?->type();

        if (! in_array($type, [AccountType::Income, AccountType::Expense], true)) {
            return collect();
        }

        return TaxCode::query()
            ->where('is_active', true)
            ->when($type === AccountType::Income, fn ($q) => $q->forSales(), fn ($q) => $q->forPurchases())
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'applies_to']);
    }

    /**
     * The currency select only shows for a Bank / Credit Card account once
     * multi-currency is enabled.
     */
    #[Computed]
    public function showCurrencyField(): bool
    {
        return $this->company->isMulticurrencyEnabled()
            && in_array(AccountSubtype::tryFrom($this->form_subtype), [AccountSubtype::Bank, AccountSubtype::CreditCard], true);
    }

    /**
     * Opening-balance capture only applies when creating a balance-sheet
     * account whose balance isn't owned by a sub-ledger. The excluded
     * control subtypes mirror TrialBalanceImporter::BLOCKED_SUBTYPES — AR,
     * AP and Inventory balances must come from their sub-ledgers. A main
     * account takes no postings, so no opening balance either.
     */
    #[Computed]
    public function openingBalanceEligible(): bool
    {
        if ($this->editingId !== null || $this->form_is_group) {
            return false;
        }

        $subtype = AccountSubtype::tryFrom($this->form_subtype);

        if ($subtype === null || in_array($subtype->type(), [AccountType::Income, AccountType::Expense], true)) {
            return false;
        }

        return ! in_array($subtype, [
            AccountSubtype::AccountsReceivable,
            AccountSubtype::AccountsPayable,
            AccountSubtype::Inventory,
        ], true);
    }

    /**
     * Opening-balance inputs are home-currency only: a foreign-denominated
     * account needs an explicit journal entry carrying the exchange rate.
     */
    #[Computed]
    public function showOpeningBalanceFields(): bool
    {
        return $this->openingBalanceEligible && ($this->form_currency_code ?? '') === '';
    }

    #[Computed]
    public function showOpeningBalanceFxHint(): bool
    {
        return $this->openingBalanceEligible && ($this->form_currency_code ?? '') !== '';
    }

    /**
     * An account's type is fixed once it carries journal lines (draft or
     * posted) — retyping would rewrite every report those lines appear on.
     */
    #[Computed]
    public function subtypeLocked(): bool
    {
        return (bool) $this->selectedAccount?->journal_lines_exists;
    }

    /**
     * An account's currency is fixed once it carries posted activity.
     */
    #[Computed]
    public function currencyLocked(): bool
    {
        return $this->subtypeLocked;
    }

    /**
     * Whether the "main account" box can change: a system account or one with
     * transactions can't become a main account, and one with sub-accounts must
     * stay one.
     */
    #[Computed]
    public function groupLocked(): bool
    {
        $account = $this->selectedAccount;

        if ($account === null) {
            return false;
        }

        return $account->is_group
            ? $account->children_count > 0
            : ($account->is_system || $this->subtypeLocked);
    }

    /**
     * Soft warning when the entered name matches another active account
     * (case-insensitive). Informational only — duplicates remain saveable.
     */
    #[Computed]
    public function duplicateNameWarning(): ?string
    {
        $name = mb_strtolower(trim($this->form_name));

        if ($name === '') {
            return null;
        }

        $exists = $this->allAccounts->contains(
            fn (Account $a) => $a->is_active
                && $a->id !== $this->editingId
                && mb_strtolower($a->name) === $name
        );

        return $exists ? __('Another active account already has this name.') : null;
    }

    /**
     * The subtypes of the chosen account type (all of them until a type is picked).
     *
     * @return array<int, array{value: string, label: string}>
     */
    #[Computed]
    public function subtypeOptions(): array
    {
        $type = $this->resolveAccountType($this->form_type);

        return collect(AccountSubtype::cases())
            ->filter(fn (AccountSubtype $s) => $type === null || $s->type() === $type)
            ->map(fn (AccountSubtype $s) => [
                'value' => $s->value,
                'label' => $type === null ? "{$s->type()->label()}: {$s->label()}" : $s->label(),
            ])
            ->values()
            ->all();
    }

    public function isSystemBeingEdited(): bool
    {
        return $this->selectedAccount?->is_system === true;
    }

    /**
     * The valid `subtype` column values for the import template, shown in the
     * import modal's help text so users know what to put in that column.
     *
     * @return list<string>
     */
    #[Computed]
    public function importSubtypeValues(): array
    {
        return array_map(fn (AccountSubtype $s) => $s->value, AccountSubtype::cases());
    }

    /**
     * How many previewed rows would actually be created. The importer only fills
     * summary['created'] on commit, so the preview count is derived from the rows
     * flagged 'create' (everything else is a skip of an existing code).
     */
    #[Computed]
    public function importCreatableCount(): int
    {
        return collect($this->importPreviewRows ?? [])
            ->where('action', 'create')
            ->count();
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->reset([
            'form_code', 'suggestedCode', 'form_name', 'form_type', 'form_subtype',
            'form_parent_id', 'form_is_group', 'form_requires_cost_center',
            'form_default_cost_center_id', 'form_is_frozen',
            'form_description', 'form_cash_flow_activity',
            'form_gifi_code', 'form_default_tax_code_id', 'form_currency_code',
            'form_is_active', 'form_use_in_transfers', 'form_use_for_expenses', 'editingId',
            'form_opening_balance', 'form_opening_balance_as_of',
        ]);
        $this->form_is_active = true;
    }
}; ?>

@php
    $selected = $this->selectedAccount;
    $ledgerUrl = $selected ? route('reports.general-ledger', ['company' => $company->slug, 'account' => $selected->id]) : null;
    $treeKey = trim($search) !== '' ? 'q'.crc32($search.($showInactive ? '1' : '0')) : 't'.($showInactive ? '1' : '0');
@endphp

<section class="w-full">
    <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Chart of Accounts') }}</flux:heading>
            <flux:subheading>{{ __('Pick an account in the tree to view or edit it. New adds a sub-account under the selected main account, with its code filled in.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button variant="primary" icon="plus" wire:click="addNew" data-test="new-account-button">
                {{ __('New') }}
            </flux:button>
            <flux:button icon="folder-plus" wire:click="openCreateCustomType" data-test="new-account-type-button">
                {{ __('New type') }}
            </flux:button>
            <flux:button icon="check" type="submit" form="account-form" data-test="account-toolbar-save">
                {{ __('Save') }}
            </flux:button>
            <flux:button
                icon="trash"
                variant="danger"
                wire:click="deleteAccount"
                wire:confirm="{{ __('Delete this account? This cannot be undone.') }}"
                :disabled="$selected === null"
                data-test="account-delete-button"
            >
                {{ __('Delete') }}
            </flux:button>
            <flux:button icon="eye" :href="$ledgerUrl" wire:navigate :disabled="$ledgerUrl === null" data-test="account-ledger-link">
                {{ __('View ledger') }}
            </flux:button>

            <flux:dropdown align="end">
                <flux:button icon="ellipsis-horizontal" icon:trailing="chevron-down">{{ __('More') }}</flux:button>
                <flux:menu>
                    <flux:menu.item icon="arrow-up-tray" wire:click="openImport" data-test="import-accounts-button">{{ __('Import') }}</flux:menu.item>
                    <flux:menu.item icon="squares-2x2" :href="route('accounts.cost-centers', ['company' => $company->slug])" wire:navigate>{{ __('Cost centers') }}</flux:menu.item>
                    @if ($selected && ! $selected->is_system)
                        <flux:menu.separator />
                        <flux:menu.item icon="{{ $selected->is_active ? 'eye-slash' : 'eye' }}" wire:click="toggleActive({{ $selected->id }})">
                            {{ $selected->is_active ? __('Deactivate') : __('Activate') }}
                        </flux:menu.item>
                        <flux:menu.item icon="arrows-pointing-in" wire:click="openMerge({{ $selected->id }})" data-test="merge-account-button">
                            {{ __('Merge…') }}
                        </flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        {{-- The tree --}}
        <div class="flex min-h-[28rem] flex-col rounded-lg border border-border bg-white p-3 dark:bg-zinc-900">
            <div class="mb-3 flex items-center gap-2">
                <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search code or name…') }}" icon="magnifying-glass" size="sm" class="flex-1" data-test="accounts-search" />
                <flux:switch wire:model.live="showInactive" :label="__('Show inactive')" />
            </div>

            <ul
                x-data="{ activeId: @js($editingId) }"
                x-effect="activeId = $wire.editingId"
                class="flex-1 space-y-1 overflow-y-auto lg:max-h-[70vh]"
                data-test="accounts-tree"
            >
                @forelse ($this->tree as $root)
                    <li wire:key="{{ $treeKey }}-type-{{ $root['type'] }}" x-data="{ open: true }">
                        <div @class([
                            'flex items-center gap-1 rounded-md px-1 py-1',
                            'bg-accent/10 ring-1 ring-accent/40' => $selectedType === $root['type'] && $editingId === null,
                            'hover:bg-muted' => ! ($selectedType === $root['type'] && $editingId === null),
                        ])>
                            <button type="button" x-on:click="open = ! open" class="flex size-5 shrink-0 items-center justify-center text-muted-foreground hover:text-foreground" x-bind:aria-expanded="open">
                                <flux:icon.plus-circle x-show="! open" x-cloak variant="micro" />
                                <flux:icon.minus-circle x-show="open" variant="micro" />
                            </button>
                            <button type="button" wire:click="selectType('{{ $root['type'] }}')" class="flex-1 text-start text-sm font-bold" data-test="account-type-root">
                                {{ $root['label'] }}
                            </button>
                            @if ($root['isCustom'])
                                <div class="flex items-center gap-0.5">
                                    <button
                                        type="button"
                                        wire:click.stop="openEditCustomType({{ $root['customId'] }})"
                                        class="rounded p-1 text-muted-foreground hover:bg-background hover:text-foreground"
                                        title="{{ __('Edit account type') }}"
                                        data-test="edit-custom-type-{{ $root['customId'] }}"
                                    >
                                        <flux:icon.pencil-square variant="micro" />
                                    </button>
                                    <button
                                        type="button"
                                        wire:click.stop="deleteCustomType({{ $root['customId'] }})"
                                        wire:confirm="{{ __('Delete this account type?') }}"
                                        class="rounded p-1 text-muted-foreground hover:bg-background hover:text-rose-600"
                                        title="{{ __('Delete account type') }}"
                                        data-test="delete-custom-type-{{ $root['customId'] }}"
                                    >
                                        <flux:icon.trash variant="micro" />
                                    </button>
                                </div>
                            @endif
                        </div>
                        <ul x-show="open" class="ms-3 border-s border-border ps-2">
                            @foreach ($root['children'] as $node)
                                @include('partials.tree-node', [
                                    'node' => $node,
                                    'selectedId' => $editingId,
                                    'select' => 'openEdit',
                                    'openIds' => $this->openIds,
                                    'keyPrefix' => $treeKey,
                                ])
                            @endforeach
                        </ul>
                    </li>
                @empty
                    <li class="py-8 text-center text-sm text-muted-foreground">{{ __('No accounts match your search.') }}</li>
                @endforelse
            </ul>
        </div>

        {{-- The selected account --}}
        <div
            wire:loading.class="opacity-60 transition-opacity"
            wire:target="openEdit,selectType,addNew,addChild"
            class="rounded-lg border border-border bg-white p-4 dark:bg-zinc-900"
        >
            <form id="account-form" wire:submit="save" class="space-y-5">
                @if ($editLockToken)
                    <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
                @endif

                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <flux:heading size="lg">
                            @if ($selected)
                                {{ $selected->code }} — {{ $selected->displayName() }}
                            @else
                                {{ __('New account') }}
                            @endif
                        </flux:heading>
                        @if ($selected && $selected->parent)
                            <flux:text class="text-sm text-muted-foreground">{{ __('Under :parent', ['parent' => $selected->parent->code.' — '.$selected->parent->displayName()]) }}</flux:text>
                        @endif
                        @if ($this->isSystemBeingEdited())
                            <flux:subheading>{{ __('This is a system account. Its type cannot be changed.') }}</flux:subheading>
                        @elseif ($this->subtypeLocked)
                            <flux:subheading data-test="account-subtype-locked-note">{{ __('This account has transactions, so its type can no longer be changed.') }}</flux:subheading>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($selected?->is_system)
                            <flux:badge color="zinc" size="sm">{{ __('System') }}</flux:badge>
                        @endif
                        @if ($selected?->is_group)
                            <flux:badge color="amber" size="sm" icon="folder">{{ __('Main account') }}</flux:badge>
                        @endif
                        @if ($selected?->is_frozen)
                            <flux:badge color="red" size="sm" icon="lock-closed">{{ __('Frozen') }}</flux:badge>
                        @endif
                        @if ($selected && $selected->is_group)
                            <flux:button size="sm" icon="plus" wire:click="addChild({{ $selected->id }})" data-test="account-add-child">{{ __('Add sub-account') }}</flux:button>
                        @endif
                    </div>
                </div>

                @if ($selected && $this->selectedBalance)
                    <div class="flex flex-wrap gap-6 rounded-md bg-muted px-3 py-2 text-sm">
                        <div>
                            <span class="text-muted-foreground">{{ __('Balance') }}:</span>
                            <span class="font-mono" data-test="account-balance">{{ number_format($this->selectedBalance['own'] / 100, 2) }}</span>
                        </div>
                        @if ($this->selectedBalance['total'] !== null)
                            <div data-test="account-rollup-balance">
                                <span class="text-muted-foreground">{{ __('incl. sub-accounts') }}:</span>
                                <span class="font-mono">{{ number_format($this->selectedBalance['total'] / 100, 2) }}</span>
                            </div>
                        @endif
                        @if ($selected->children_count > 0)
                            <div class="text-muted-foreground">{{ __('Sub-accounts: :count', ['count' => $selected->children_count]) }}</div>
                        @endif
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    <flux:input wire:model="form_code" :label="__('Account code')" required data-test="account-code-input" />
                    <div class="md:col-span-2">
                        <flux:input wire:model.live.debounce.500ms="form_name" :label="__('Account name')" required data-test="account-name-input" />
                        @if ($this->duplicateNameWarning)
                            <flux:text class="mt-1 flex items-center gap-1 text-xs text-amber-600 dark:text-amber-400" data-test="duplicate-name-warning">
                                <flux:icon name="exclamation-triangle" class="size-4 shrink-0" />
                                {{ $this->duplicateNameWarning }}
                            </flux:text>
                        @endif
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <flux:select wire:model.live="form_type" :label="__('Account type')" required :disabled="$this->isSystemBeingEdited() || $this->subtypeLocked" data-test="account-type-select">
                        <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                        @foreach (AccountType::cases() as $type)
                            <flux:select.option :value="$type->value">{{ $this->typeHeading($type) }}</flux:select.option>
                        @endforeach
                        @foreach ($this->customTypes as $customType)
                            <flux:select.option :value="'custom:'.$customType->id">{{ $customType->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="form_subtype" :label="__('Balance sheet group')" required :disabled="$this->isSystemBeingEdited() || $this->subtypeLocked" data-test="account-subtype-select">
                        <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                        @foreach ($this->subtypeOptions as $option)
                            <flux:select.option :value="$option['value']">{{ $option['label'] }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:select wire:model.live="form_parent_id" :label="__('Main account (parent)')" :description="__('Leave empty for a top-level account.')" data-test="account-parent-select">
                    <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                    @foreach ($this->parentOptions as $option)
                        <flux:select.option :value="$option['value']">{{ $option['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:checkbox
                    wire:model.live="form_is_group"
                    :label="__('Main account (holds sub-accounts)')"
                    :description="__('A main account only totals its sub-accounts; entries post to the sub-accounts.')"
                    :disabled="$this->groupLocked"
                    data-test="account-is-group"
                />
                @error('form_is_group') <flux:text class="text-sm text-rose-600">{{ $message }}</flux:text> @enderror

                <flux:separator />

                @if (! $form_is_group)
                    <div class="space-y-4" data-test="account-cost-center-fields">
                        <flux:checkbox
                            wire:model.live="form_requires_cost_center"
                            :label="__('Requires a cost center')"
                            :description="__('Every entry on this account must name a cost center. Documents use the default below.')"
                            data-test="account-requires-cost-center"
                        />

                        <flux:select wire:model="form_default_cost_center_id" :label="__('Default cost center')" :required="$form_requires_cost_center" data-test="account-default-cost-center">
                            <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                            @foreach ($this->costCenterOptions as $center)
                                <flux:select.option :value="$center->id">{{ $center->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        @if ($this->costCenterOptions->isEmpty())
                            <flux:text class="text-sm text-muted-foreground">
                                {{ __('No cost centers yet.') }}
                                <flux:link :href="route('accounts.cost-centers', ['company' => $company->slug])" wire:navigate>{{ __('Add cost centers') }}</flux:link>
                            </flux:text>
                        @endif
                    </div>
                @endif

                @if ($this->showCurrencyField)
                    <flux:select
                        wire:model="form_currency_code"
                        :label="__('Currency')"
                        :description="__('Foreign-denominated Bank / Credit Card account. Fixed once it has activity.')"
                        :disabled="$this->currencyLocked"
                        data-test="account-currency-select"
                    >
                        <flux:select.option value="">{{ $company->currency_code }} ({{ __('home') }})</flux:select.option>
                        @foreach ($this->currencyOptions as $code)
                            <flux:select.option :value="$code">{{ $code }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                <div class="flex flex-wrap gap-6">
                    <flux:checkbox wire:model="form_is_frozen" :label="__('Freeze account')" :description="__('A frozen account keeps its history but accepts no new entries.')" data-test="account-is-frozen" />
                    <flux:switch wire:model="form_is_active" :label="__('Active')" />
                </div>

                @if ($this->showOpeningBalanceFields)
                    @if (\App\Models\OpeningBalanceState::for($company) !== null && auth()->user()?->ownsCompany($company))
                        <flux:callout icon="scale" data-test="account-opening-balance-workspace-hint">
                            <flux:callout.text>
                                {{ __('This company has an Opening Balances workspace — balances entered there stay reconciled against your draft trial balance.') }}
                                <flux:link :href="route('opening-balances.index', ['company' => $company->slug])" wire:navigate>{{ __('Open it') }}</flux:link>
                            </flux:callout.text>
                        </flux:callout>
                    @endif
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <flux:input
                            wire:model="form_opening_balance"
                            :label="__('Opening balance (optional)')"
                            :description="__('Posts a journal entry against Opening Balance Equity.')"
                            placeholder="0.00"
                            data-test="account-opening-balance"
                        />
                        <flux:input
                            type="date"
                            wire:model="form_opening_balance_as_of"
                            :label="__('As of')"
                            data-test="account-opening-balance-as-of"
                        />
                    </div>
                @elseif ($this->showOpeningBalanceFxHint)
                    <flux:text class="text-sm text-muted-foreground" data-test="account-opening-balance-fx-hint">
                        {{ __('Foreign-currency accounts can’t take an opening balance here — record it with a journal entry at the correct exchange rate.') }}
                    </flux:text>
                @endif

                {{-- Less common settings stay folded away. --}}
                <div x-data="{ more: false }" class="rounded-md border border-border">
                    <button type="button" x-on:click="more = ! more" class="flex w-full items-center justify-between px-3 py-2 text-sm font-medium" data-test="account-more-settings">
                        {{ __('More settings') }}
                        <flux:icon.chevron-down variant="micro" x-bind:class="more && 'rotate-180'" />
                    </button>
                    <div x-show="more" x-cloak class="space-y-4 border-t border-border p-3">
                        <flux:textarea wire:model="form_description" :label="__('Description')" rows="2" />

                        <flux:select wire:model="form_cash_flow_activity" :label="__('Cash flow activity')" :description="__('Override which section this account appears under on the Statement of Cash Flows. Only applies to balance-sheet accounts.')" data-test="account-cash-flow-activity-select">
                            <flux:select.option value="">{{ __('Auto (classify by type)') }}</flux:select.option>
                            @foreach (CashFlowActivity::cases() as $activity)
                                <flux:select.option :value="$activity->value">{{ __($activity->label()) }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($company->mapsGifiCodes())
                            <flux:select
                                wire:model="form_gifi_code"
                                :label="__('GIFI line')"
                                :description="__('The CRA GIFI code this account maps to on the GIFI Statement.')"
                                data-test="account-gifi-select"
                            >
                                <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                                @foreach (\App\Support\Gifi\GifiCatalog::options() as $sectionLabel => $options)
                                    @foreach ($options as $option)
                                        <flux:select.option :value="$option['value']">{{ $sectionLabel }}: {{ $option['label'] }}</flux:select.option>
                                    @endforeach
                                @endforeach
                            </flux:select>
                        @endif

                        @if ($this->showDefaultTaxCodeField)
                            <flux:select
                                wire:model="form_default_tax_code_id"
                                :label="__('Default tax code')"
                                :description="__('Pre-selected tax code for transaction lines posting to this account.')"
                                data-test="account-default-tax-code-select"
                            >
                                <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                                @foreach ($this->taxCodeOptions as $taxCode)
                                    <flux:select.option :value="$taxCode->id">{{ $taxCode->label() }} — {{ $taxCode->displayName() }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif

                        @if ($form_subtype && ! in_array($form_subtype, [\App\Enums\AccountSubtype::Bank->value, \App\Enums\AccountSubtype::AccountsReceivable->value, \App\Enums\AccountSubtype::AccountsPayable->value], true))
                            <flux:switch wire:model="form_use_in_transfers" :label="__('Include in transfers')" :description="__('Makes this account available in the From / To dropdowns when recording a transfer (e.g. a line of credit).')" />
                        @endif

                        @if ($this->showUseForExpensesField)
                            <flux:switch wire:model="form_use_for_expenses" :label="__('Use to pay expenses')" :description="__('Makes this account available under Paid from on an expense (e.g. a Shareholder Loan when an owner pays a business cost personally).')" data-test="account-use-for-expenses" />
                        @endif

                        @if ($editingId)
                            <div>
                                <flux:label>{{ __('Account ID (API)') }}</flux:label>
                                <div class="mt-1 font-mono text-sm text-muted-foreground">{{ $editingId }}</div>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="flex justify-end gap-2">
                    @if ($selected)
                        <flux:button variant="filled" wire:click="addNew" type="button">{{ __('New') }}</flux:button>
                    @endif
                    <flux:button variant="primary" type="submit" data-test="account-save-button">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </div>
    </div>

    <flux:modal name="account-merge" class="max-w-lg">
        <form wire:submit="merge" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Merge account') }}</flux:heading>
                @if ($mergingId && ($mergingAccount = Account::find($mergingId)))
                    <flux:subheading>{{ $mergingAccount->code }} — {{ $mergingAccount->displayName() }}</flux:subheading>
                @endif
            </div>

            <flux:callout variant="warning" icon="exclamation-triangle">
                <flux:callout.text>
                    {{ __('Merging cannot be undone. All transaction history, defaults, and sub-accounts move to the account you choose, and this account is deactivated and removed from the list.') }}
                </flux:callout.text>
            </flux:callout>

            <flux:select wire:model="mergeTargetId" :label="__('Merge into')" data-test="account-merge-target">
                <flux:select.option value="">{{ __('— Select account —') }}</flux:select.option>
                @foreach ($this->mergeTargets as $option)
                    <flux:select.option :value="$option['value']">{{ $option['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($mergingId)
                <flux:text class="text-sm text-muted-foreground">{{ $this->mergeSummary }}</flux:text>
            @endif

            <flux:checkbox wire:model="mergeConfirmed" :label="__('I understand this cannot be undone.')" data-test="account-merge-confirm" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" type="submit" data-test="account-merge-submit">{{ __('Merge') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="account-import" class="max-w-2xl">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Import accounts') }}</flux:heading>
                <flux:subheading>{{ __('Bulk-add accounts from a CSV. Codes that already exist are left untouched.') }}</flux:subheading>
            </div>

            <flux:callout icon="information-circle">
                <flux:callout.text>
                    <p>{{ __('Download the template, fill in one account per row, then upload it here.') }}</p>
                    <p class="mt-2">{{ __('The "subtype" column accepts one of:') }}</p>
                    <p class="mt-1 font-mono text-xs break-words">{{ implode(', ', $this->importSubtypeValues) }}</p>
                    <p class="mt-2">{{ __('To nest sub-accounts, put the parent\'s code in "parent_code" and list the parent before its children.') }}</p>
                </flux:callout.text>
            </flux:callout>

            <flux:button
                icon="arrow-down-tray"
                size="sm"
                variant="filled"
                :href="route('accounts.template', ['company' => $company->slug])"
                target="_blank"
                data-test="download-accounts-template"
            >
                {{ __('Download template') }}
            </flux:button>

            <div>
                <label class="mb-2 block text-sm font-medium">{{ __('CSV file') }}</label>
                <input type="file" wire:model="importFile" accept=".csv,.txt" class="block w-full text-sm" data-test="accounts-import-file" />
                <div wire:loading wire:target="importFile" class="mt-2 text-sm text-muted-foreground">{{ __('Uploading…') }}</div>
                @error('importFile')
                    <p class="mt-2 text-sm text-rose-600" data-test="accounts-import-file-error">{{ $message }}</p>
                @enderror
            </div>

            @if ($importErrors)
                <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 dark:border-rose-900 dark:bg-rose-950/40" data-test="accounts-import-errors">
                    <p class="mb-1 text-sm font-medium text-rose-700 dark:text-rose-300">{{ __('Problems found') }}</p>
                    <ul class="list-inside list-disc text-sm text-rose-700 dark:text-rose-300">
                        @foreach ($importErrors as $error)
                            <li>{{ $error['row'] > 0 ? __('Row :n: ', ['n' => $error['row']]) : '' }}{{ $error['message'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($importPreviewRows !== null)
                <div data-test="accounts-import-preview">
                    <p class="mb-2 text-sm text-muted-foreground">
                        {{ __(':create to create · :skip skipped (already exist) · :rows row(s) total', [
                            'create' => $this->importCreatableCount,
                            'skip' => $importSummary['skipped_existing'] ?? 0,
                            'rows' => $importSummary['rows'] ?? 0,
                        ]) }}
                    </p>
                    @if ($importPreviewRows)
                        <div class="max-h-64 overflow-y-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                            <table class="w-full text-sm">
                                <thead class="sticky top-0 bg-zinc-50 text-left dark:bg-zinc-800">
                                    <tr>
                                        <th class="px-3 py-2 font-medium">{{ __('Row') }}</th>
                                        <th class="px-3 py-2 font-medium">{{ __('Code') }}</th>
                                        <th class="px-3 py-2 font-medium">{{ __('Name') }}</th>
                                        <th class="px-3 py-2 font-medium">{{ __('Parent') }}</th>
                                        <th class="px-3 py-2 font-medium">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($importPreviewRows as $row)
                                        <tr class="border-t border-zinc-100 dark:border-zinc-800">
                                            <td class="px-3 py-1.5 text-muted-foreground">{{ $row['row'] }}</td>
                                            <td class="px-3 py-1.5 font-mono">{{ $row['code'] }}</td>
                                            <td class="px-3 py-1.5">{{ $row['name'] }}</td>
                                            <td class="px-3 py-1.5 text-muted-foreground" data-test="accounts-import-preview-parent">{{ $row['parent'] ?? '' }}</td>
                                            <td class="px-3 py-1.5">{{ $row['action'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                @if ($importPreviewRows === null)
                    <flux:button variant="primary" wire:click="previewImport" :disabled="! $importFile" data-test="accounts-import-preview-button">
                        {{ __('Preview') }}
                    </flux:button>
                @else
                    <flux:button
                        variant="primary"
                        wire:click="runImport"
                        :disabled="$this->importCreatableCount === 0 || ! empty($importErrors)"
                        data-test="accounts-import-submit"
                    >
                        {{ __('Import') }}
                    </flux:button>
                @endif
            </div>
        </div>
    </flux:modal>

    <flux:modal name="custom-account-type" wire:model="showCustomTypeModal" class="max-w-md" data-test="custom-account-type-modal">
        <form wire:submit="saveCustomType" class="space-y-4">
            <flux:heading size="lg">
                {{ $editingCustomTypeId ? __('Edit account type') : __('New account type') }}
            </flux:heading>

            <flux:input
                wire:model="customTypeName"
                :label="__('Type name')"
                placeholder="{{ __('e.g. Other Expenses') }}"
                required
                data-test="custom-type-name-input"
            />

            <flux:select
                wire:model="customTypeBaseType"
                :label="__('Accounting classification')"
                :description="__('Determines debit/credit behavior and where accounts appear in financial reports.')"
                required
                data-test="custom-type-base-select"
            >
                @foreach (AccountType::cases() as $type)
                    <flux:select.option :value="$type->value">{{ $this->typeHeading($type) }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="custom-type-save-button">
                    {{ __('Save') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <x-edit-lock.takeover-modal :pending="$editLockPendingTakeover" />
</section>
