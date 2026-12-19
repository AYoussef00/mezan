<?php

use App\Hr\Actions\DecideLeaveRequest;
use App\Hr\Actions\SaveLeaveRequest;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\LeavePolicy;
use App\Hr\Models\LeaveRequest;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Leave requests')] class extends Component {
    use EnsuresHrEnabled;
    use WithPagination;

    public Company $company;

    public ?int $employeeProfileId = null;

    public ?int $leavePolicyId = null;

    public string $startsOn = '';

    public string $endsOn = '';

    public string $reason = '';

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
        $this->startsOn = now()->toDateString();
        $this->endsOn = now()->toDateString();
    }

    #[Computed]
    public function requests()
    {
        return LeaveRequest::query()
            ->with(['employeeProfile.contact', 'leavePolicy'])
            ->orderByDesc('id')
            ->paginate(25);
    }

    #[Computed]
    public function profiles()
    {
        return EmployeeProfile::query()->with('contact')->get();
    }

    #[Computed]
    public function policies()
    {
        return LeavePolicy::query()->where('is_active', true)->orderBy('name')->get();
    }

    public function openCreate(): void
    {
        $this->employeeProfileId = null;
        $this->leavePolicyId = null;
        $this->startsOn = now()->toDateString();
        $this->endsOn = now()->toDateString();
        $this->reason = '';
        Flux::modal('hr-leave-request-form')->show();
    }

    public function save(SaveLeaveRequest $save): void
    {
        $this->validate([
            'employeeProfileId' => ['required', 'integer'],
            'leavePolicyId' => ['required', 'integer'],
            'startsOn' => ['required', 'date'],
            'endsOn' => ['required', 'date'],
            'reason' => ['nullable', 'string'],
        ]);

        $save->handle([
            'employee_profile_id' => $this->employeeProfileId,
            'leave_policy_id' => $this->leavePolicyId,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'reason' => $this->reason !== '' ? $this->reason : null,
        ]);

        Flux::modal('hr-leave-request-form')->close();
        unset($this->requests);
    }

    public function approve(int $id, DecideLeaveRequest $decide): void
    {
        $decide->approve(LeaveRequest::findOrFail($id), auth()->user());
        unset($this->requests);
    }

    public function reject(int $id, DecideLeaveRequest $decide): void
    {
        $decide->reject(LeaveRequest::findOrFail($id), auth()->user());
        unset($this->requests);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Leave requests') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Approve or reject employee leave.') }}</flux:text>
        </div>
        <flux:button wire:click="openCreate" icon="plus" variant="primary">{{ __('Request') }}</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Employee') }}</th>
                    <th class="px-4 py-2">{{ __('Policy') }}</th>
                    <th class="px-4 py-2">{{ __('Dates') }}</th>
                    <th class="px-4 py-2">{{ __('Days') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->requests as $request)
                    <tr class="border-t border-border" wire:key="hr-leave-{{ $request->id }}">
                        <td class="px-4 py-2">{{ $request->employeeProfile?->contact?->display_name }}</td>
                        <td class="px-4 py-2">{{ $request->leavePolicy?->name }}</td>
                        <td class="px-4 py-2">{{ \App\Support\Locales::formatDate($request->starts_on, $company->jurisdiction->shortDateFormat()) }} – {{ \App\Support\Locales::formatDate($request->ends_on, $company->jurisdiction->shortDateFormat()) }}</td>
                        <td class="px-4 py-2">{{ $request->days }}</td>
                        <td class="px-4 py-2">{{ $request->status->label() }}</td>
                        <td class="px-4 py-2 text-right">
                            @if ($request->status === LeaveRequestStatus::Pending)
                                <flux:button size="sm" wire:click="approve({{ $request->id }})">{{ __('Approve') }}</flux:button>
                                <flux:button size="sm" wire:click="reject({{ $request->id }})">{{ __('Reject') }}</flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No leave requests yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->requests->links() }}

    <flux:modal name="hr-leave-request-form" class="max-w-md">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ __('New leave request') }}</flux:heading>
            <flux:select wire:model="employeeProfileId" :label="__('Employee')">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->profiles as $profile)
                    <flux:select.option value="{{ $profile->id }}">{{ $profile->contact?->display_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="leavePolicyId" :label="__('Policy')">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->policies as $policy)
                    <flux:select.option value="{{ $policy->id }}">{{ $policy->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input type="date" wire:model="startsOn" :label="__('Starts')" required />
                <flux:input type="date" wire:model="endsOn" :label="__('Ends')" required />
            </div>
            <flux:textarea wire:model="reason" :label="__('Reason')" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-leave-request-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Submit') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
