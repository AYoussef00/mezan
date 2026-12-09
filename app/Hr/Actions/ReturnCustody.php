<?php

namespace App\Hr\Actions;

use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Models\CustodyAssignment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ReturnCustody
{
    public function handle(CustodyAssignment $assignment, ?string $returnedOn = null, ?string $notes = null): CustodyAssignment
    {
        return DB::transaction(function () use ($assignment, $returnedOn, $notes): CustodyAssignment {
            $assignment->refresh();

            if ($assignment->status !== CustodyAssignmentStatus::Assigned) {
                throw new RuntimeException(__('Only assigned custody can be returned.'));
            }

            $assignment->fill([
                'status' => CustodyAssignmentStatus::Returned,
                'returned_on' => $returnedOn ?? now()->toDateString(),
                'notes' => $notes ?? $assignment->notes,
            ]);
            $assignment->save();

            return $assignment->fresh(['custodyItem', 'employeeProfile.contact']);
        });
    }
}
