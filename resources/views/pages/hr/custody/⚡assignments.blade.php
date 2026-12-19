<?php

use App\Hr\Actions\AssignCustody;
use App\Hr\Actions\ReturnCustody;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Models\CustodyAssignment;
use App\Hr\Models\CustodyItem;
use App\Hr\Models\EmployeeProfile;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Custody assignments')] class extends Component {
    use EnsuresHrEnabled;
    use WithPagination;

    public Company $company;

    public ?int $custodyItemId = null;

    public ?int $employeeProfileId = null;

    public string $assignedOn = '';

    public string $acknowledgment = '';

    public string $notes = '';

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
        $this->assignedOn = now()->toDateString();
    }

    #[Computed]
    public function assignments()
    {
        return CustodyAssignment::query()
            ->with(['custodyItem', 'employeeProfile.contact'])
            ->orderByDesc('id')
            ->paginate(25);
    }

    #[Computed]
    public function items()
    {
        return CustodyItem::query()->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function profiles()
    {
        return EmployeeProfile::query()->with('contact')->get();
    }

    public function openAssign(): void
    {
        $this->custodyItemId = null;
        $this->employeeProfileId = null;
        $this->assignedOn = now()->toDateString();
        $this->acknowledgment = '';
        $this->notes = '';
        Flux::modal('hr-custody-assign-form')->show();
    }

    public function assign(AssignCustody $assign): void
    {
        $this->validate([
            'custodyItemId' => ['required', 'integer'],
            'employeeProfileId' => ['required', 'integer'],
            'assignedOn' => ['required', 'date'],
            'acknowledgment' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        $assign->handle([
            'custody_item_id' => $this->custodyItemId,
            'employee_profile_id' => $this->employeeProfileId,
            'assigned_on' => $this->assignedOn,
            'acknowledgment' => $this->acknowledgment !== '' ? $this->acknowledgment : null,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ]);

        Flux::modal('hr-custody-assign-form')->close();
        unset($this->assignments);
    }

    public function returnItem(int $id, ReturnCustody $return): void
    {
        $return->handle(CustodyAssignment::findOrFail($id));
        unset($this->assignments);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Custody assignments') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Track what is currently assigned to each employee.') }}</flux:text>
        </div>
        <flux:button wire:click="openAssign" icon="plus" variant="primary">{{ __('Assign') }}</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Item') }}</th>
                    <th class="px-4 py-2">{{ __('Employee') }}</th>
                    <th class="px-4 py-2">{{ __('Assigned') }}</th>
                    <th class="px-4 py-2">{{ __('Returned') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->assignments as $assignment)
                    <tr class="border-t border-border" wire:key="hr-asg-{{ $assignment->id }}">
                        <td class="px-4 py-2">{{ $assignment->custodyItem?->name }}</td>
                        <td class="px-4 py-2">{{ $assignment->employeeProfile?->contact?->display_name }}</td>
                        <td class="px-4 py-2">{{ \App\Support\Locales::formatDate($assignment->assigned_on, $company->jurisdiction->shortDateFormat()) }}</td>
                        <td class="px-4 py-2">{{ $assignment->returned_on ? \App\Support\Locales::formatDate($assignment->returned_on, $company->jurisdiction->shortDateFormat()) : '—' }}</td>
                        <td class="px-4 py-2">{{ $assignment->status->label() }}</td>
                        <td class="px-4 py-2 text-right">
                            @if ($assignment->status === CustodyAssignmentStatus::Assigned)
                                <flux:button size="sm" wire:click="returnItem({{ $assignment->id }})">{{ __('Return') }}</flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No custody assignments yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->assignments->links() }}

    <flux:modal name="hr-custody-assign-form" class="max-w-md">
        <form wire:submit="assign" class="space-y-4">
            <flux:heading size="lg">{{ __('Assign custody') }}</flux:heading>
            <flux:select wire:model="custodyItemId" :label="__('Item')">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->items as $item)
                    <flux:select.option value="{{ $item->id }}">{{ $item->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="employeeProfileId" :label="__('Employee')">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->profiles as $profile)
                    <flux:select.option value="{{ $profile->id }}">{{ $profile->contact?->display_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="date" wire:model="assignedOn" :label="__('Assigned on')" required />
            <flux:textarea wire:model="acknowledgment" :label="__('Acknowledgment')" rows="2" />
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="2" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-custody-assign-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Assign') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
