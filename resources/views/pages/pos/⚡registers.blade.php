<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\PosRegister;
use App\Models\SalesReceipt;
use App\Models\Warehouse;
use App\Services\Pos\PosAccess;
use App\Services\Pos\PosAccounts;
use App\Services\Pos\PosDevices;
use App\Services\Inventory\WarehouseAccess;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Registers')] class extends Component {
    public Company $company;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';
    public string $code = '';
    public ?int $warehouseId = null;
    public ?int $locationId = null;
    public ?int $cashAccountId = null;
    public int $paperWidth = 80;
    public bool $pricesIncludeTax = true;
    public string $receiptFooter = '';
    public string $maxDiscount = '0';
    public string $pin = '';
    public bool $clearPin = false;
    public bool $active = true;

    /** @var array<int, array{kind: string, account_id: ?int}> */
    public array $methods = [];

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->authorizePage();
        $this->loadMethods();
    }

    public function hydrate(): void
    {
        $this->authorizePage();
    }

    private function authorizePage(): void
    {
        abort_unless(PosAccess::sells(auth()->user(), $this->company) && PosAccess::manages(auth()->user(), $this->company), 403);
        abort_if(app()->bound('current_company') && ! app('current_company')->is($this->company), 403);
    }

    #[Computed]
    public function registers(): Collection
    {
        return PosRegister::query()->where('company_id', $this->company->id)
            ->with(['warehouse', 'location', 'cashAccount', 'openSession'])->orderBy('code')->get()->keyBy('id');
    }

    #[Computed]
    public function warehouses(): Collection
    {
        return Warehouse::query()->where('company_id', $this->company->id)->where('kind', 'physical')->orderBy('code')->get()->keyBy('id');
    }

    #[Computed]
    public function locations(): Collection
    {
        return Location::query()->where('company_id', $this->company->id)->orderBy('name')->get()->keyBy('id');
    }

    /** A drawer is cash on hand: a bank-type account. */
    #[Computed]
    public function drawerAccounts(): Collection
    {
        return Account::query()->where('company_id', $this->company->id)->where('is_active', true)
            ->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->get()->keyBy('id');
    }

    /** Where card and transfer receipts settle until the bank pays out. */
    #[Computed]
    public function settlementAccounts(): Collection
    {
        return Account::query()->where('company_id', $this->company->id)->where('is_active', true)
            ->where('type', AccountType::Asset->value)
            ->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::UndepositedFunds->value, AccountSubtype::CurrentAsset->value])
            ->orderBy('code')->get()->keyBy('id');
    }

    #[Computed]
    public function paymentMethods(): Collection
    {
        return PaymentMethod::query()->where('company_id', $this->company->id)->where('is_active', true)
            ->where('is_cheque', false)->orderBy('id')->get()->keyBy('id');
    }

    /** The code is part of every receipt number, so it is frozen once a receipt carries it. */
    #[Computed]
    public function codeLocked(): bool
    {
        return $this->editingId !== null && SalesReceipt::query()->where('pos_register_id', $this->editingId)->exists();
    }

    private function loadMethods(): void
    {
        $this->methods = $this->paymentMethods->map(fn (PaymentMethod $method) => [
            'kind' => $method->kind ?? 'other',
            'account_id' => $method->account_id,
        ])->all();
    }

    public function openCreate(): void
    {
        $this->resetValidation();
        $this->reset('editingId', 'name', 'code', 'locationId', 'cashAccountId', 'paperWidth', 'pricesIncludeTax', 'receiptFooter', 'maxDiscount', 'pin', 'clearPin', 'active');
        $this->warehouseId = WarehouseAccess::main($this->company->id)->id;
        unset($this->warehouses);
        $this->code = 'R'.str_pad((string) ($this->registers->count() + 1), 2, '0', STR_PAD_LEFT);
        Flux::modal('register-form')->show();
    }

    public function openEdit(int $id): void
    {
        $register = $this->registers->get($id);
        abort_unless($register, 404);
        $this->resetValidation();
        $this->reset('pin', 'clearPin');
        $this->editingId = $id;
        $this->name = $register->name;
        $this->code = $register->code;
        $this->warehouseId = $register->warehouse_id;
        $this->locationId = $register->location_id;
        $this->cashAccountId = $register->cash_account_id;
        $this->paperWidth = (int) $register->paper_width;
        $this->pricesIncludeTax = $register->prices_include_tax;
        $this->receiptFooter = $register->receipt_footer ?? '';
        $this->maxDiscount = (string) (float) $register->max_discount_pct;
        $this->active = $register->is_active;
        Flux::modal('register-form')->show();
    }

    public function save(): void
    {
        $this->code = strtoupper(trim($this->code));
        $this->name = trim($this->name);
        $this->validate([
            'name' => ['required', 'max:80'],
            'code' => ['required', 'regex:/^[A-Z0-9]{1,8}$/',
                Rule::unique('pos_registers', 'code')->where('company_id', $this->company->id)->ignore($this->editingId)],
            'warehouseId' => ['required', 'integer', Rule::in($this->warehouses->keys()->all())],
            'locationId' => ['nullable', 'integer', Rule::in($this->locations->keys()->all())],
            'cashAccountId' => ['nullable', 'integer', Rule::in($this->drawerAccounts->keys()->all()),
                Rule::unique('pos_registers', 'cash_account_id')->where('company_id', $this->company->id)->ignore($this->editingId)],
            'paperWidth' => ['required', Rule::in([58, 80])],
            'pricesIncludeTax' => ['boolean'],
            'receiptFooter' => ['nullable', 'max:500'],
            'maxDiscount' => ['required', 'numeric', 'between:0,100'],
            'pin' => ['nullable', 'regex:/^\d{4,12}$/'],
            'active' => ['boolean'],
        ], [], [
            'code' => __('pos.admin.code'),
            'cashAccountId' => __('pos.admin.cash_account'),
            'pin' => __('pos.admin.manager_pin'),
        ]);

        DB::transaction(function () {
            $register = $this->editingId === null
                ? new PosRegister(['company_id' => $this->company->id])
                : PosRegister::query()->where('company_id', $this->company->id)->lockForUpdate()->findOrFail($this->editingId);

            $code = $this->codeLocked ? $register->code : $this->code;
            $register->fill([
                'name' => $this->name,
                'code' => $code,
                'warehouse_id' => $this->warehouseId,
                'location_id' => $this->locationId,
                'cash_account_id' => $this->cashAccountId ?? PosAccounts::drawer($this->company, $code, $this->name),
                'paper_width' => $this->paperWidth,
                'prices_include_tax' => $this->pricesIncludeTax,
                'receipt_footer' => trim($this->receiptFooter) ?: null,
                'max_discount_pct' => $this->maxDiscount,
                'is_active' => $this->active,
            ]);
            if ($this->pin !== '' || $this->clearPin) {
                $register->setManagerPin($this->clearPin ? null : $this->pin);
            }
            $register->save();
        });

        $this->reset('pin', 'clearPin');
        unset($this->registers, $this->drawerAccounts, $this->settlementAccounts);
        Flux::modal('register-form')->close();
        Flux::toast(variant: 'success', text: __('pos.admin.saved'));
    }

    public function unpair(int $id): void
    {
        $register = PosRegister::query()->where('company_id', $this->company->id)->findOrFail($id);
        PosDevices::unpair($register);
        unset($this->registers);
        Flux::toast(variant: 'success', text: __('pos.admin.saved'));
    }

    public function cardClearing(int $methodId): void
    {
        abort_unless($this->paymentMethods->has($methodId), 404);
        $this->methods[$methodId]['account_id'] = PosAccounts::cardClearing($this->company);
        unset($this->settlementAccounts);
    }

    public function saveMethods(): void
    {
        $this->resetValidation();
        $this->validate([
            'methods' => ['array'],
            'methods.*.kind' => ['required', Rule::in(PaymentMethod::KINDS)],
            'methods.*.account_id' => ['nullable', 'integer', Rule::in($this->settlementAccounts->keys()->all())],
        ]);
        abort_if(array_diff(array_keys($this->methods), $this->paymentMethods->keys()->all()), 403);

        DB::transaction(function () {
            foreach ($this->methods as $id => $row) {
                $this->paymentMethods->get($id)->forceFill([
                    'kind' => $row['kind'],
                    'account_id' => $row['kind'] === 'cash' ? null : ($row['account_id'] ?: null),
                ])->save();
            }
        });

        unset($this->paymentMethods);
        Flux::toast(variant: 'success', text: __('pos.admin.saved'));
    }
}; ?>

<section class="w-full space-y-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('pos.admin.registers_title') }}</flux:heading>
            <flux:text>{{ __('pos.admin.registers_intro') }}</flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button icon="calculator" :href="route('pos.terminal', $company)">{{ __('pos.admin.open_terminal') }}</flux:button>
            <flux:button variant="primary" icon="plus" wire:click="openCreate">{{ __('pos.admin.new_register') }}</flux:button>
        </div>
    </div>

    <ul class="divide-y divide-border rounded-lg border border-border">
        @forelse ($this->registers as $register)
            <li wire:key="register-{{ $register->id }}" class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <bdi class="font-mono text-sm text-muted-foreground">{{ $register->code }}</bdi>
                        <span class="break-words font-medium">{{ $register->name }}</span>
                        @if ($register->isPaired())
                            <flux:badge color="green" size="sm">{{ __('pos.admin.paired') }}</flux:badge>
                        @else
                            <flux:badge size="sm">{{ __('pos.admin.not_paired') }}</flux:badge>
                        @endif
                        @if ($register->openSession)
                            <flux:badge color="blue" size="sm">{{ __('pos.session_status.open') }}</flux:badge>
                        @endif
                        @if (! $register->is_active)
                            <flux:badge color="zinc" size="sm">{{ __('pos.admin.inactive') }}</flux:badge>
                        @endif
                    </div>
                    <flux:text class="break-words">
                        {{ collect([
                            $register->warehouse?->name,
                            $register->cashAccount ? $register->cashAccount->code.' '.$register->cashAccount->name : null,
                            $register->paper_width.' mm',
                            $register->device_label,
                            $register->last_seen_at ? __('pos.admin.last_seen').': '.$register->last_seen_at->diffForHumans() : null,
                            $register->last_sequence ? __('pos.admin.last_number').': '.$register->receiptNumber($register->last_sequence) : null,
                        ])->filter()->join(' · ') }}
                    </flux:text>
                </div>
                <div class="flex gap-2">
                    @if ($register->isPaired())
                        <flux:button variant="ghost" size="sm" icon="link-slash" wire:click="unpair({{ $register->id }})" wire:confirm="{{ __('pos.admin.unpair_confirm') }}">{{ __('pos.admin.unpair') }}</flux:button>
                    @endif
                    <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $register->id }})">{{ __('pos.admin.edit_register') }}</flux:button>
                </div>
            </li>
        @empty
            <li class="p-6 text-center text-sm text-muted-foreground">{{ __('pos.ui.no_registers') }}</li>
        @endforelse
    </ul>

    <form wire:submit="saveMethods" class="space-y-4">
        <div>
            <flux:heading size="lg" level="2">{{ __('pos.admin.payment_methods') }}</flux:heading>
            <flux:text>{{ __('pos.admin.payment_methods_intro') }}</flux:text>
        </div>
        <ul class="divide-y divide-border rounded-lg border border-border">
            @foreach ($this->paymentMethods as $method)
                <li wire:key="method-{{ $method->id }}" class="grid gap-3 p-4 sm:grid-cols-[1fr_12rem_minmax(0,18rem)] sm:items-start">
                    <span class="font-medium sm:pt-2">{{ $method->displayName() }}</span>
                    <flux:select wire:model.live="methods.{{ $method->id }}.kind" :aria-label="__('pos.admin.kind')">
                        @foreach (\App\Models\PaymentMethod::KINDS as $kind)
                            <option value="{{ $kind }}">{{ __('pos.admin.kinds.'.$kind) }}</option>
                        @endforeach
                    </flux:select>
                    @if (in_array($methods[$method->id]['kind'] ?? 'other', ['card', 'transfer'], true))
                        <div class="space-y-1">
                            <flux:select wire:model="methods.{{ $method->id }}.account_id" :aria-label="__('pos.admin.account')">
                                <option value="">—</option>
                                @foreach ($this->settlementAccounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>
                                @endforeach
                            </flux:select>
                            <flux:error name="methods.{{ $method->id }}.account_id" />
                            @if (empty($methods[$method->id]['account_id']))
                                <flux:text class="text-amber-600 dark:text-amber-400">{{ __('pos.admin.needs_account') }}</flux:text>
                                @if (($methods[$method->id]['kind'] ?? null) === 'card')
                                    <flux:button size="xs" variant="ghost" icon="plus" wire:click="cardClearing({{ $method->id }})">{{ __('pos.admin.card_clearing_auto') }}</flux:button>
                                @endif
                            @endif
                        </div>
                    @else
                        <span></span>
                    @endif
                </li>
            @endforeach
        </ul>
        <div class="flex justify-end">
            <flux:button type="submit" variant="primary">{{ __('pos.ui.save') }}</flux:button>
        </div>
    </form>

    <flux:modal name="register-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">{{ $editingId ? __('pos.admin.edit_register') : __('pos.admin.new_register') }}</flux:heading>
            <flux:input wire:model="name" :label="__('pos.admin.name')" maxlength="80" required />
            <flux:input wire:model="code" :label="__('pos.admin.code')" :description="__('pos.admin.code_help')" maxlength="8" dir="ltr" :disabled="$this->codeLocked" required />
            <flux:select wire:model="warehouseId" :label="__('pos.admin.warehouse')" required>
                @foreach ($this->warehouses as $warehouse)
                    @if ($warehouse->is_active || $warehouse->id === $warehouseId)
                        <option value="{{ $warehouse->id }}">{{ $warehouse->code }} · {{ $warehouse->name }}</option>
                    @endif
                @endforeach
            </flux:select>
            <flux:select wire:model="locationId" :label="__('pos.admin.location')">
                <option value="">—</option>
                @foreach ($this->locations as $location)
                    @if ($location->is_active || $location->id === $locationId)
                        <option value="{{ $location->id }}">{{ $location->name }}</option>
                    @endif
                @endforeach
            </flux:select>
            <flux:select wire:model="cashAccountId" :label="__('pos.admin.cash_account')">
                <option value="">{{ __('pos.admin.cash_account_auto') }}</option>
                @foreach ($this->drawerAccounts as $account)
                    <option value="{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>
                @endforeach
            </flux:select>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="paperWidth" :label="__('pos.admin.paper_width')">
                    <option value="80">80 mm</option>
                    <option value="58">58 mm</option>
                </flux:select>
                <flux:input wire:model="maxDiscount" type="number" min="0" max="100" step="0.5" :label="__('pos.admin.max_discount')" />
            </div>
            <flux:switch wire:model="pricesIncludeTax" :label="__('pos.admin.prices_include_tax')" />
            <div class="space-y-2">
                <flux:input wire:model="pin" type="password" inputmode="numeric" autocomplete="new-password" maxlength="12" :label="__('pos.admin.manager_pin')" :description="__('pos.admin.manager_pin_help')" />
                @if ($editingId && $this->registers->get($editingId)?->manager_pin_hash)
                    <flux:checkbox wire:model="clearPin" :label="__('pos.admin.clear_pin')" />
                @endif
            </div>
            <flux:textarea wire:model="receiptFooter" :label="__('pos.admin.receipt_footer')" rows="2" maxlength="500" />
            <flux:switch wire:model="active" :label="__('pos.admin.active')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('pos.ui.cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('pos.ui.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
