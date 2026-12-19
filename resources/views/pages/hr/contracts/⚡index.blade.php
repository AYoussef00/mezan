<?php

use App\Hr\Actions\SaveContract;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Enums\ContractType;
use App\Hr\Models\Contract;
use App\Hr\Models\EmployeeProfile;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Contracts')] class extends Component {
    use EnsuresHrEnabled;
    use WithPagination;

    public Company $company;

    public ?int $editingId = null;

    public ?int $employeeProfileId = null;

    public string $contractType = 'full_time';

    public string $title = '';

    public string $startsOn = '';

    public string $endsOn = '';

    public string $probationEndsOn = '';

    public string $salary = '';

    public string $housingAllowance = '';

    public string $transportAllowance = '';

    public string $otherAllowance = '';

    public string $currency = '';

    public bool $isActive = true;

    public string $notes = '';

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
        $this->currency = (string) $company->currency_code;
        $this->startsOn = now()->toDateString();
    }

    #[Computed]
    public function contracts()
    {
        return Contract::query()
            ->with(['employeeProfile.contact'])
            ->orderByDesc('starts_on')
            ->paginate(25);
    }

    #[Computed]
    public function profiles()
    {
        return EmployeeProfile::query()->with('contact')->orderBy('id')->get();
    }

    public function openCreate(): void
    {
        $this->editingId = null;
        $this->employeeProfileId = null;
        $this->contractType = ContractType::FullTime->value;
        $this->title = '';
        $this->startsOn = now()->toDateString();
        $this->endsOn = '';
        $this->probationEndsOn = '';
        $this->salary = '';
        $this->housingAllowance = '';
        $this->transportAllowance = '';
        $this->otherAllowance = '';
        $this->currency = (string) $this->company->currency_code;
        $this->isActive = true;
        $this->notes = '';
        Flux::modal('hr-contract-form')->show();
    }

    public function openEdit(int $id): void
    {
        $contract = Contract::findOrFail($id);
        $this->editingId = $contract->id;
        $this->employeeProfileId = $contract->employee_profile_id;
        $this->contractType = $contract->contract_type->value;
        $this->title = (string) ($contract->title ?? '');
        $this->startsOn = $contract->starts_on->toDateString();
        $this->endsOn = optional($contract->ends_on)?->toDateString() ?? '';
        $this->probationEndsOn = optional($contract->probation_ends_on)?->toDateString() ?? '';
        $this->salary = $contract->salary_cents !== null ? number_format($contract->salary_cents / 100, 2, '.', '') : '';
        $this->housingAllowance = $contract->housing_allowance_cents !== null ? number_format($contract->housing_allowance_cents / 100, 2, '.', '') : '';
        $this->transportAllowance = $contract->transport_allowance_cents !== null ? number_format($contract->transport_allowance_cents / 100, 2, '.', '') : '';
        $this->otherAllowance = $contract->other_allowance_cents !== null ? number_format($contract->other_allowance_cents / 100, 2, '.', '') : '';
        $this->currency = (string) ($contract->currency ?? $this->company->currency_code);
        $this->isActive = $contract->is_active;
        $this->notes = (string) ($contract->notes ?? '');
        Flux::modal('hr-contract-form')->show();
    }

    public function save(SaveContract $save): void
    {
        $this->validate([
            'employeeProfileId' => ['required', 'integer'],
            'contractType' => ['required', 'string'],
            'title' => ['nullable', 'string', 'max:255'],
            'startsOn' => ['required', 'date'],
            'endsOn' => ['nullable', 'date'],
            'probationEndsOn' => ['nullable', 'date'],
            'salary' => ['nullable', 'numeric', 'min:0'],
            'housingAllowance' => ['nullable', 'numeric', 'min:0'],
            'transportAllowance' => ['nullable', 'numeric', 'min:0'],
            'otherAllowance' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'isActive' => ['boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        $contract = $this->editingId ? Contract::findOrFail($this->editingId) : null;
        $toCents = fn (string $value): ?int => $value !== '' ? (int) round(((float) $value) * 100) : null;

        $save->handle([
            'employee_profile_id' => $this->employeeProfileId,
            'contract_type' => $this->contractType,
            'title' => $this->title,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn !== '' ? $this->endsOn : null,
            'probation_ends_on' => $this->probationEndsOn !== '' ? $this->probationEndsOn : null,
            'salary_cents' => $toCents($this->salary),
            'housing_allowance_cents' => $toCents($this->housingAllowance),
            'transport_allowance_cents' => $toCents($this->transportAllowance),
            'other_allowance_cents' => $toCents($this->otherAllowance),
            'currency' => $this->currency,
            'is_active' => $this->isActive,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ], $contract);

        Flux::modal('hr-contract-form')->close();
        unset($this->contracts);
    }

    public function money(?int $cents): string
    {
        if ($cents === null) {
            return '—';
        }

        return number_format($cents / 100, 2);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Contracts') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Employment agreements with basic salary and allowances.') }}</flux:text>
        </div>
        <flux:button wire:click="openCreate" icon="plus" variant="primary">{{ __('Contract') }}</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Employee') }}</th>
                    <th class="px-4 py-2">{{ __('Type') }}</th>
                    <th class="px-4 py-2">{{ __('Basic salary') }}</th>
                    <th class="px-4 py-2">{{ __('Monthly total') }}</th>
                    <th class="px-4 py-2">{{ __('Starts') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->contracts as $contract)
                    <tr class="border-t border-border" wire:key="hr-contract-{{ $contract->id }}" data-test="hr-contract-row">
                        <td class="px-4 py-2">
                            <button type="button" class="font-medium hover:underline" wire:click="openEdit({{ $contract->id }})">
                                {{ $contract->employeeProfile?->contact?->display_name }}
                            </button>
                        </td>
                        <td class="px-4 py-2">{{ $contract->contract_type->label() }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $this->money($contract->salary_cents) }} {{ $contract->currency }}</td>
                        <td class="px-4 py-2 tabular-nums font-medium">{{ $this->money($contract->monthlyTotalCents()) }} {{ $contract->currency }}</td>
                        <td class="px-4 py-2">{{ \App\Support\Locales::formatDate($contract->starts_on, $company->jurisdiction->shortDateFormat()) }}</td>
                        <td class="px-4 py-2">{{ $contract->is_active ? __('Active') : __('Inactive') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No contracts yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->contracts->links() }}

    <flux:modal name="hr-contract-form" class="max-w-lg">
        <form wire:submit="save" class="space-y-4" data-test="hr-contract-form">
            <flux:heading size="lg">{{ $editingId ? __('Edit contract') : __('New contract') }}</flux:heading>
            <flux:select wire:model="employeeProfileId" :label="__('Employee')">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->profiles as $profile)
                    <flux:select.option value="{{ $profile->id }}">{{ $profile->contact?->display_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="contractType" :label="__('Type')">
                @foreach (ContractType::cases() as $type)
                    <flux:select.option value="{{ $type->value }}">{{ $type->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="title" :label="__('Title')" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input type="date" wire:model="startsOn" :label="__('Starts on')" required />
                <flux:input type="date" wire:model="endsOn" :label="__('Ends on')" />
            </div>
            <flux:input type="date" wire:model="probationEndsOn" :label="__('Probation ends on')" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="salary" :label="__('Basic salary')" data-test="hr-contract-basic" />
                <flux:input wire:model="currency" :label="__('Currency')" maxlength="3" />
                <flux:input wire:model="housingAllowance" :label="__('Housing allowance')" data-test="hr-contract-housing" />
                <flux:input wire:model="transportAllowance" :label="__('Transport allowance')" data-test="hr-contract-transport" />
                <flux:input wire:model="otherAllowance" :label="__('Other allowance')" data-test="hr-contract-other" />
            </div>
            <flux:switch wire:model="isActive" :label="__('Active')" />
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-contract-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
