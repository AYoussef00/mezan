<?php

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\Location;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\WarehouseAccess;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Warehouses')] class extends Component {
    public Company $company;

    #[Locked]
    public ?int $editingId = null;

    public string $code = '';
    public string $name = '';
    public string $kind = 'physical';
    public ?int $locationId = null;
    public string $address = '';
    public bool $active = true;

    public ?int $memberId = null;
    public bool $restricted = false;
    public array $grants = [];

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->authorizePage();
    }

    public function hydrate(): void
    {
        $this->authorizePage();
    }

    private function authorizePage(): void
    {
        abort_unless(auth()->user()?->canAccessSection($this->company, Section::Inventory), 403);
        abort_if(app()->bound('current_company') && ! app('current_company')->is($this->company), 403);
    }

    #[Computed]
    public function owner(): bool
    {
        return auth()->user()->ownsCompany($this->company);
    }

    #[Computed]
    public function canCreate(): bool
    {
        return WarehouseAccess::canCreate($this->company);
    }

    #[Computed]
    public function manageable(): Collection
    {
        return WarehouseAccess::manageable($this->company)->keyBy('id');
    }

    #[Computed]
    public function warehouses(): Collection
    {
        return WarehouseAccess::visible($this->company)->keyBy('id')->union($this->manageable)->sortBy('code');
    }

    #[Computed]
    public function locations(): Collection
    {
        return Location::query()->where('company_id', $this->company->id)->orderBy('name')->get()->keyBy('id');
    }

    public function openCreate(): void
    {
        abort_unless($this->canCreate, 403);
        $this->resetValidation();
        $this->reset('editingId', 'code', 'name', 'kind', 'locationId', 'address', 'active');
        Flux::modal('warehouse-form')->show();
    }

    public function openEdit(int $id): void
    {
        $warehouse = $this->manageable->get($id);
        abort_unless($warehouse, 403);
        $this->resetValidation();
        $this->editingId = $id;
        $this->code = $warehouse->code;
        $this->name = $warehouse->name;
        $this->kind = $warehouse->kind;
        $this->locationId = $warehouse->location_id;
        $this->address = $warehouse->address ?? '';
        $this->active = $warehouse->is_active;
        Flux::modal('warehouse-form')->show();
    }

    public function save(): void
    {
        abort_unless($this->editingId === null
            ? $this->canCreate
            : $this->manageable->has($this->editingId), 403);

        $this->code = mb_strtoupper(trim($this->code));
        $this->name = trim($this->name);
        $this->validate([
            'code' => ['required', 'max:32', 'regex:/^[\pL\pN][\pL\pN_.-]*$/u', Rule::notIn(['TRANSIT']),
                Rule::unique('warehouses', 'code')->where('company_id', $this->company->id)->ignore($this->editingId)],
            'name' => ['required', 'max:255'],
            'kind' => ['required', Rule::in(['physical', 'quarantine'])],
            'address' => ['nullable', 'max:1000'],
            'locationId' => ['nullable', 'integer'],
            'active' => ['boolean'],
        ]);

        DB::transaction(function () {
            $warehouse = $this->editingId === null
                ? new Warehouse(['company_id' => $this->company->id])
                : Warehouse::query()->where('company_id', $this->company->id)->lockForUpdate()->findOrFail($this->editingId);

            $warehouse->fill([
                'code' => $this->code, 'name' => $this->name, 'kind' => $this->kind,
                'location_id' => $this->locationId, 'address' => trim($this->address) ?: null, 'is_active' => $this->active,
            ])->save();
        });

        unset($this->manageable, $this->warehouses);
        Flux::modal('warehouse-form')->close();
        Flux::toast(variant: 'success', text: __('warehouses.saved'));
    }

    #[Computed]
    public function members(): Collection
    {
        abort_unless($this->owner, 403);

        return $this->company->members()->wherePivot('role', '!=', CompanyRole::Owner->value)->orderBy('name')->get();
    }

    public function openPermissions(): void
    {
        abort_unless($this->owner, 403);
        $this->resetValidation();
        $this->reset('memberId', 'restricted', 'grants');
        Flux::modal('warehouse-permissions')->show();
    }

    public function updatedMemberId(): void
    {
        abort_unless($this->owner, 403);
        $this->reset('restricted', 'grants');
        $this->resetValidation();
        if ($this->memberId === null) {
            return;
        }

        abort_unless($this->members->contains('id', $this->memberId), 403);
        $rows = WarehouseMember::query()->where('company_id', $this->company->id)
            ->where('user_id', $this->memberId)->get();
        $this->restricted = $rows->isNotEmpty();
        foreach ($rows as $row) {
            foreach (WarehouseMember::ABILITIES as $ability) {
                $this->grants[$row->warehouse_id][$ability] = $row->{'can_'.$ability};
            }
        }
    }

    public function savePermissions(): void
    {
        abort_unless($this->owner, 403);
        $this->validate([
            'memberId' => ['required', 'integer'],
            'grants' => ['array'],
            'grants.*' => ['array:'.implode(',', WarehouseMember::ABILITIES)],
            'grants.*.*' => ['boolean'],
        ]);
        abort_if(array_diff(array_keys($this->grants), $this->manageable->keys()->all()), 403);

        DB::transaction(function () {
            $membership = $this->company->memberships()->where('user_id', $this->memberId)->lockForUpdate()->first();
            abort_unless($membership && $membership->role !== CompanyRole::Owner, 403);
            WarehouseMember::query()->where('company_id', $this->company->id)->where('user_id', $this->memberId)->delete();
            if (! $this->restricted) {
                return;
            }

            // Retain explicit denials even if every box is unchecked. Only switching
            // back to inherited permissions may remove all rows for a member.
            foreach ($this->manageable as $warehouse) {
                $selected = $this->grants[$warehouse->id] ?? [];
                $flags = [];
                foreach (WarehouseMember::ABILITIES as $ability) {
                    $flags['can_'.$ability] = ! empty($selected['view']) && ! empty($selected[$ability]);
                }
                $warehouse->members()->create($flags + ['company_id' => $this->company->id, 'user_id' => $this->memberId]);
            }
        });

        Flux::modal('warehouse-permissions')->close();
        Flux::toast(variant: 'success', text: __('warehouses.permissions_saved'));
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('warehouses.title') }}</flux:heading>
            <flux:text>{{ __('warehouses.intro') }}</flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($this->owner)
                <flux:button icon="users" wire:click="openPermissions">{{ __('warehouses.permissions') }}</flux:button>
            @endif
            @if ($this->canCreate)
                <flux:button variant="primary" icon="plus" wire:click="openCreate">{{ __('warehouses.create') }}</flux:button>
            @endif
        </div>
    </div>

    <ul class="divide-y divide-border rounded-lg border border-border">
        @forelse ($this->warehouses as $warehouse)
            <li wire:key="warehouse-{{ $warehouse->id }}" class="flex items-center gap-3 p-4">
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <bdi class="font-mono text-sm text-muted-foreground">{{ $warehouse->code }}</bdi>
                        <span class="break-words font-medium">{{ $warehouse->name }}</span>
                        @if ($warehouse->code === 'MAIN')
                            <flux:badge color="blue" size="sm">{{ __('warehouses.default') }}</flux:badge>
                        @elseif ($warehouse->kind === 'quarantine')
                            <flux:badge color="amber" size="sm">{{ __('warehouses.quarantine') }}</flux:badge>
                        @endif
                        @if (! $warehouse->is_active)
                            <flux:badge size="sm">{{ __('warehouses.inactive') }}</flux:badge>
                        @endif
                    </div>
                    @if ($warehouse->location_id || $warehouse->address)
                        <flux:text class="break-words">{{ collect([$this->locations->get($warehouse->location_id)?->name, $warehouse->address])->filter()->join(' · ') }}</flux:text>
                    @endif
                </div>
                @if ($this->manageable->has($warehouse->id))
                    <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $warehouse->id }})">{{ __('warehouses.edit') }}</flux:button>
                @endif
            </li>
        @empty
            <li class="p-6 text-center text-sm text-muted-foreground">{{ __('warehouses.empty') }}</li>
        @endforelse
    </ul>

    @if ($this->manageable->isNotEmpty() || $this->canCreate)
        <flux:modal name="warehouse-form" class="w-full max-w-lg">
            <form wire:submit="save" class="space-y-5">
                <flux:heading size="lg">{{ $editingId ? __('warehouses.edit_title') : __('warehouses.create') }}</flux:heading>
                @php($main = $this->manageable->get($editingId)?->code === 'MAIN')
                <flux:input wire:model="code" :label="__('warehouses.code')" maxlength="32" :disabled="$main" required />
                <flux:input wire:model="name" :label="__('warehouses.name')" maxlength="255" required />
                <flux:select wire:model="kind" :label="__('warehouses.kind')" :disabled="$editingId !== null">
                    <option value="physical">{{ __('warehouses.physical') }}</option>
                    <option value="quarantine">{{ __('warehouses.quarantine') }}</option>
                </flux:select>
                <flux:select wire:model="locationId" :label="__('warehouses.location')">
                    <option value="">{{ __('warehouses.no_location') }}</option>
                    @foreach ($this->locations as $location)
                        @if ($location->is_active || $location->id === $locationId)
                            <option value="{{ $location->id }}">{{ $location->name }}</option>
                        @endif
                    @endforeach
                </flux:select>
                <flux:textarea wire:model="address" :label="__('warehouses.address')" rows="2" maxlength="1000" />
                <flux:switch wire:model="active" :label="__('warehouses.active')" :disabled="$main" />
                <flux:error name="active" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="filled">{{ __('warehouses.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ __('warehouses.save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($this->owner)
        <flux:modal name="warehouse-permissions" class="w-full max-w-3xl">
            <form wire:submit="savePermissions" class="space-y-5">
                <flux:heading size="lg">{{ __('warehouses.permissions') }}</flux:heading>
                @if ($this->members->isEmpty())
                    <flux:text>{{ __('warehouses.no_members') }}</flux:text>
                @else
                    <flux:select wire:model.live="memberId" :label="__('warehouses.member')">
                        <option value="">{{ __('warehouses.select_member') }}</option>
                        @foreach ($this->members as $member)
                            <option value="{{ $member->id }}">{{ $member->name }} ({{ $member->email }})</option>
                        @endforeach
                    </flux:select>
                    @if ($memberId)
                        <div class="space-y-2" wire:key="member-{{ $memberId }}">
                            <flux:switch wire:model.live="restricted" :label="__('warehouses.restrict')" />
                            <flux:text>{{ $restricted ? __('warehouses.allowlist') : __('warehouses.inherit') }}</flux:text>
                            @if ($restricted)
                                <div class="max-h-[45vh] space-y-3 overflow-y-auto">
                                    @foreach ($this->manageable as $site)
                                        <fieldset wire:key="grants-{{ $memberId }}-{{ $site->id }}" class="rounded-lg border border-border p-3">
                                            <legend class="px-1 text-sm font-medium">{{ $site->code }} · {{ $site->name }}</legend>
                                            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                                <flux:checkbox wire:model.live="grants.{{ $site->id }}.view" :label="__('warehouses.abilities.view')" />
                                                @foreach (array_slice(\App\Models\WarehouseMember::ABILITIES, 1) as $ability)
                                                    <flux:checkbox wire:model="grants.{{ $site->id }}.{{ $ability }}" :label="__('warehouses.abilities.'.$ability)" :disabled="empty($grants[$site->id]['view'])" />
                                                @endforeach
                                            </div>
                                        </fieldset>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                @endif
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="filled">{{ __('warehouses.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" :disabled="! $memberId">{{ __('warehouses.save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</section>
