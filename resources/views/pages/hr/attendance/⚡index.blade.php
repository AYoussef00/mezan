<?php

use App\Hr\Actions\SaveAttendanceRecord;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Enums\AttendanceStatus;
use App\Hr\Models\AttendanceRecord;
use App\Hr\Models\EmployeeProfile;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Attendance')] class extends Component {
    use EnsuresHrEnabled;
    use WithPagination;

    public Company $company;

    #[Url(as: 'day')]
    public string $day = '';

    public ?int $employeeProfileId = null;

    public string $workedOn = '';

    public string $checkIn = '';

    public string $checkOut = '';

    public string $status = 'present';

    public string $notes = '';

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
        if ($this->day === '') {
            $this->day = now()->toDateString();
        }
        $this->workedOn = $this->day;
    }

    #[Computed]
    public function records()
    {
        return AttendanceRecord::query()
            ->with('employeeProfile.contact')
            ->when($this->day !== '', fn ($q) => $q->whereDate('worked_on', $this->day))
            ->orderByDesc('worked_on')
            ->orderBy('check_in')
            ->paginate(50);
    }

    #[Computed]
    public function profiles()
    {
        return EmployeeProfile::query()->with('contact')->get();
    }

    public function openCreate(): void
    {
        $this->employeeProfileId = null;
        $this->workedOn = $this->day !== '' ? $this->day : now()->toDateString();
        $this->checkIn = '09:00';
        $this->checkOut = '17:00';
        $this->status = AttendanceStatus::Present->value;
        $this->notes = '';
        Flux::modal('hr-attendance-form')->show();
    }

    public function save(SaveAttendanceRecord $save): void
    {
        $this->validate([
            'employeeProfileId' => ['required', 'integer'],
            'workedOn' => ['required', 'date'],
            'checkIn' => ['nullable', 'date_format:H:i'],
            'checkOut' => ['nullable', 'date_format:H:i'],
            'status' => ['required', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        $save->handle([
            'employee_profile_id' => $this->employeeProfileId,
            'worked_on' => $this->workedOn,
            'check_in' => $this->checkIn !== '' ? $this->checkIn : null,
            'check_out' => $this->checkOut !== '' ? $this->checkOut : null,
            'status' => $this->status,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ]);

        Flux::modal('hr-attendance-form')->close();
        unset($this->records);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Attendance') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Daily check-in / check-out with date, time, hours and lateness.') }}</flux:text>
        </div>
        <div class="flex gap-2">
            <flux:input type="date" wire:model.live="day" />
            <flux:button wire:click="openCreate" icon="plus" variant="primary">{{ __('Record') }}</flux:button>
        </div>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Employee') }}</th>
                    <th class="px-4 py-2">{{ __('Date') }}</th>
                    <th class="px-4 py-2">{{ __('Check in') }}</th>
                    <th class="px-4 py-2">{{ __('Check out') }}</th>
                    <th class="px-4 py-2">{{ __('Hours') }}</th>
                    <th class="px-4 py-2">{{ __('Late (min)') }}</th>
                    <th class="px-4 py-2">{{ __('Early leave (min)') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                    <th class="px-4 py-2">{{ __('Notes') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->records as $record)
                    <tr class="border-t border-border" wire:key="hr-att-{{ $record->id }}">
                        <td class="px-4 py-2">
                            @if ($record->employeeProfile)
                                <a href="{{ route('hr.employees.show', [$company, $record->employeeProfile]) }}" class="hover:underline" wire:navigate>
                                    {{ $record->employeeProfile->contact?->display_name }}
                                </a>
                            @endif
                        </td>
                        <td class="px-4 py-2 tabular-nums">{{ \App\Support\Locales::formatDate($record->worked_on, $company->jurisdiction->shortDateFormat()) }}</td>
                        <td class="px-4 py-2 tabular-nums font-mono">{{ $record->checkInLabel() }}</td>
                        <td class="px-4 py-2 tabular-nums font-mono">{{ $record->checkOutLabel() }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $record->worked_hours ?? '—' }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $record->late_minutes }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $record->early_leave_minutes }}</td>
                        <td class="px-4 py-2">{{ $record->status->label() }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $record->notes }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ __('No attendance for this day.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->records->links() }}

    <flux:modal name="hr-attendance-form" class="max-w-md">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ __('Attendance record') }}</flux:heading>
            <flux:select wire:model="employeeProfileId" :label="__('Employee')">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->profiles as $profile)
                    <flux:select.option value="{{ $profile->id }}">{{ $profile->contact?->display_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="date" wire:model="workedOn" :label="__('Date')" required />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input type="time" wire:model="checkIn" :label="__('Check in time')" />
                <flux:input type="time" wire:model="checkOut" :label="__('Check out time')" />
            </div>
            <flux:select wire:model="status" :label="__('Status')">
                @foreach (AttendanceStatus::cases() as $status)
                    <flux:select.option value="{{ $status->value }}">{{ $status->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="2" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-attendance-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
