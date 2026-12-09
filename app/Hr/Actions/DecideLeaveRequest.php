<?php

namespace App\Hr\Actions;

use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Models\LeaveBalance;
use App\Hr\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class DecideLeaveRequest
{
    public function approve(LeaveRequest $request, User $actor, ?string $note = null): LeaveRequest
    {
        return $this->decide($request, $actor, LeaveRequestStatus::Approved, $note);
    }

    public function reject(LeaveRequest $request, User $actor, ?string $note = null): LeaveRequest
    {
        return $this->decide($request, $actor, LeaveRequestStatus::Rejected, $note);
    }

    private function decide(
        LeaveRequest $request,
        User $actor,
        LeaveRequestStatus $status,
        ?string $note,
    ): LeaveRequest {
        return DB::transaction(function () use ($request, $actor, $status, $note): LeaveRequest {
            $request->refresh();

            if ($request->status !== LeaveRequestStatus::Pending) {
                throw new RuntimeException(__('Only pending leave requests can be decided.'));
            }

            if ($status === LeaveRequestStatus::Approved) {
                $request->loadMissing('leavePolicy');

                $balance = LeaveBalance::query()->firstOrCreate(
                    [
                        'employee_profile_id' => $request->employee_profile_id,
                        'leave_policy_id' => $request->leave_policy_id,
                    ],
                    [
                        'company_id' => $request->company_id,
                        'balance_days' => (float) ($request->leavePolicy?->annual_days ?? 0),
                    ],
                );

                if ((float) $balance->balance_days + 0.00001 < (float) $request->days) {
                    throw ValidationException::withMessages([
                        'days' => __('Insufficient leave balance.'),
                    ]);
                }

                $balance->balance_days = (float) $balance->balance_days - (float) $request->days;
                $balance->save();
            }

            $request->fill([
                'status' => $status,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);
            $request->save();

            return $request->fresh(['employeeProfile.contact', 'leavePolicy', 'decidedBy']);
        });
    }
}
