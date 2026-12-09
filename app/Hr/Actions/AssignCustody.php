<?php

namespace App\Hr\Actions;

use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Models\CustodyAssignment;
use App\Hr\Models\CustodyItem;
use App\Hr\Models\EmployeeProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AssignCustody
{
    /**
     * @param  array{
     *   custody_item_id: int,
     *   employee_profile_id: int,
     *   assigned_on: string,
     *   acknowledgment?: ?string,
     *   notes?: ?string
     * }  $data
     */
    public function handle(array $data): CustodyAssignment
    {
        return DB::transaction(function () use ($data): CustodyAssignment {
            $item = CustodyItem::query()->where('is_active', true)->whereKey($data['custody_item_id'])->first();
            if ($item === null) {
                throw ValidationException::withMessages([
                    'custody_item_id' => __('Select an active custody item.'),
                ]);
            }

            if (! EmployeeProfile::whereKey($data['employee_profile_id'])->exists()) {
                throw ValidationException::withMessages([
                    'employee_profile_id' => __('Select an HR employee profile.'),
                ]);
            }

            $open = CustodyAssignment::query()
                ->where('custody_item_id', $item->id)
                ->where('status', CustodyAssignmentStatus::Assigned)
                ->exists();

            if ($open) {
                throw new RuntimeException(__('This custody item is already assigned.'));
            }

            return CustodyAssignment::query()->create([
                'custody_item_id' => $item->id,
                'employee_profile_id' => $data['employee_profile_id'],
                'assigned_on' => $data['assigned_on'],
                'status' => CustodyAssignmentStatus::Assigned,
                'acknowledgment' => $data['acknowledgment'] ?? null,
                'notes' => $data['notes'] ?? null,
            ])->fresh(['custodyItem', 'employeeProfile.contact']);
        });
    }
}
