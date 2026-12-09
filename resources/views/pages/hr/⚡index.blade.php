<?php

use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\AttendanceRecord;
use App\Hr\Models\Contract;
use App\Hr\Models\CustodyAssignment;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\LeaveRequest;
use App\Hr\Models\PayRun;
use App\Models\Company;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('HR')] class extends Component {
    use EnsuresHrEnabled;

    public Company $company;

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'employees' => EmployeeProfile::query()->count(),
            'contracts' => Contract::query()->where('is_active', true)->count(),
            'pending_leave' => LeaveRequest::query()->where('status', LeaveRequestStatus::Pending)->count(),
            'open_custody' => CustodyAssignment::query()->where('status', CustodyAssignmentStatus::Assigned)->count(),
            'attendance_today' => AttendanceRecord::query()->whereDate('worked_on', now()->toDateString())->count(),
            'open_pay_runs' => PayRun::query()->whereIn('status', [PayRunStatus::Draft, PayRunStatus::Calculated])->count(),
        ];
    }
}; ?>

<section class="w-full space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Human Resources') }}</flux:heading>
        <flux:text class="text-muted-foreground">{{ __('Employee profiles, contracts, leave, attendance, payroll and custody.') }}</flux:text>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <a href="{{ route('hr.employees.index', $company) }}" class="rounded-lg border border-border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-900">
            <flux:text class="text-sm text-muted-foreground">{{ __('Profiles') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->stats['employees'] }}</div>
        </a>
        <a href="{{ route('hr.contracts.index', $company) }}" class="rounded-lg border border-border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-900">
            <flux:text class="text-sm text-muted-foreground">{{ __('Active contracts') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->stats['contracts'] }}</div>
        </a>
        <a href="{{ route('hr.payroll.index', $company) }}" class="rounded-lg border border-border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-900" data-test="hr-overview-payroll">
            <flux:text class="text-sm text-muted-foreground">{{ __('Open pay runs') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->stats['open_pay_runs'] }}</div>
        </a>
        <a href="{{ route('hr.leave.requests', $company) }}" class="rounded-lg border border-border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-900">
            <flux:text class="text-sm text-muted-foreground">{{ __('Pending leave') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->stats['pending_leave'] }}</div>
        </a>
        <a href="{{ route('hr.attendance.index', $company) }}" class="rounded-lg border border-border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-900">
            <flux:text class="text-sm text-muted-foreground">{{ __('Attendance today') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->stats['attendance_today'] }}</div>
        </a>
        <a href="{{ route('hr.custody.assignments', $company) }}" class="rounded-lg border border-border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-900">
            <flux:text class="text-sm text-muted-foreground">{{ __('Open custody') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->stats['open_custody'] }}</div>
        </a>
    </div>
</section>
