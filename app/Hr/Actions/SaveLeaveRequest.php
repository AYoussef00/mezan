<?php

namespace App\Hr\Actions;

use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\LeavePolicy;
use App\Hr\Models\LeaveRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveLeaveRequest
{
    /**
     * @param  array{
     *   employee_profile_id: int,
     *   leave_policy_id: int,
     *   starts_on: string,
     *   ends_on: string,
     *   days?: ?float,
     *   reason?: ?string
     * }  $data
     */
    public function handle(array $data): LeaveRequest
    {
        return DB::transaction(function () use ($data): LeaveRequest {
            if (! EmployeeProfile::whereKey($data['employee_profile_id'])->exists()) {
                throw ValidationException::withMessages([
                    'employee_profile_id' => __('Select an HR employee profile.'),
                ]);
            }

            if (! LeavePolicy::where('is_active', true)->whereKey($data['leave_policy_id'])->exists()) {
                throw ValidationException::withMessages([
                    'leave_policy_id' => __('Select an active leave policy.'),
                ]);
            }

            $start = CarbonImmutable::parse($data['starts_on'])->startOfDay();
            $end = CarbonImmutable::parse($data['ends_on'])->startOfDay();

            if ($end->lt($start)) {
                throw ValidationException::withMessages([
                    'ends_on' => __('End date must be on or after the start date.'),
                ]);
            }

            $days = $data['days'] ?? ($start->diffInDays($end) + 1);

            return LeaveRequest::query()->create([
                'employee_profile_id' => $data['employee_profile_id'],
                'leave_policy_id' => $data['leave_policy_id'],
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'days' => $days,
                'status' => LeaveRequestStatus::Pending,
                'reason' => $data['reason'] ?? null,
            ])->fresh(['employeeProfile.contact', 'leavePolicy']);
        });
    }
}
