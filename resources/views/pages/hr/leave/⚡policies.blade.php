<?php

use App\Hr\Actions\SaveLeavePolicy;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Models\LeavePolicy;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Leave policies')] class extends Component {
    use EnsuresHrEnabled;

    public Company $company;

    public ?int $editingId = null;

    public string $name = '';

    public string $code = '';

    public int $annualDays = 21;

    public bool $isPaid = true;

    public bool $isActive = true;

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
    }

    #[Computed]
    public function policies()
    {
        return LeavePolicy::query()->orderBy('name')->get();
    }

    public function openCreate(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->code = '';
        $this->annualDays = 21;
        $this->isPaid = true;
        $this->isActive = true;
        Flux::modal('hr-leave-policy-form')->show();
    }

    public function openEdit(int $id): void
    {
        $policy = LeavePolicy::findOrFail($id);
        $this->editingId = $policy->id;
        $this->name = $policy->name;
        $this->code = $policy->code;
        $this->annualDays = (int) $policy->annual_days;
        $this->isPaid = $policy->is_paid;
        $this->isActive = $policy->is_active;
        Flux::modal('hr-leave-policy-form')->show();
    }

    public function save(SaveLeavePolicy $save): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:32'],
            'annualDays' => ['required', 'integer', 'min:0', 'max:366'],
            'isPaid' => ['boolean'],
            'isActive' => ['boolean'],
        ]);

        $policy = $this->editingId ? LeavePolicy::findOrFail($this->editingId) : null;

        $save->handle([
            'name' => $this->name,
            'code' => $this->code,
            'annual_days' => $this->annualDays,
            'is_paid' => $this->isPaid,
            'is_active' => $this->isActive,
        ], $policy);

        Flux::modal('hr-leave-policy-form')->close();
        unset($this->policies);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Leave policies') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Annual entitlements used by leave requests.') }}</flux:text>
        </div>
        <flux:button wire:click="openCreate" icon="plus" variant="primary">{{ __('Policy') }}</flux:button>
    </div>

    <div class="space-y-2">
        @forelse ($this->policies as $policy)
            <button type="button" wire:click="openEdit({{ $policy->id }})" class="flex w-full items-center justify-between rounded-lg border border-border px-4 py-3 text-left hover:bg-zinc-50 dark:hover:bg-zinc-900">
                <div>
                    <div class="font-medium">{{ $policy->name }} <span class="font-mono text-xs text-muted-foreground">{{ $policy->code }}</span></div>
                    <flux:text class="text-sm">{{ __(':days days / year', ['days' => $policy->annual_days]) }} · {{ $policy->is_paid ? __('Paid') : __('Unpaid') }}</flux:text>
                </div>
                @unless ($policy->is_active)
                    <flux:badge color="zinc">{{ __('Inactive') }}</flux:badge>
                @endunless
            </button>
        @empty
            <flux:text>{{ __('No leave policies yet.') }}</flux:text>
        @endforelse
    </div>

    <flux:modal name="hr-leave-policy-form" class="max-w-md">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? __('Edit policy') : __('New policy') }}</flux:heading>
            <flux:input wire:model="name" :label="__('Name')" required />
            <flux:input wire:model="code" :label="__('Code')" required />
            <flux:input type="number" wire:model="annualDays" :label="__('Annual days')" min="0" />
            <flux:switch wire:model="isPaid" :label="__('Paid')" />
            <flux:switch wire:model="isActive" :label="__('Active')" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-leave-policy-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
