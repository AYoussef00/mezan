<?php

namespace App\Hr\Support;

use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Models\EmployeeProfile;
use Carbon\CarbonImmutable;

/**
 * Builds a chronological "employee journey" timeline from HR records.
 *
 * @phpstan-type JourneyEvent array{at: string, kind: string, title: string, detail: ?string}
 */
final class EmployeeJourney
{
    /**
     * @return list<JourneyEvent>
     */
    public static function for(EmployeeProfile $profile): array
    {
        $profile->loadMissing([
            'contracts',
            'documents',
            'leaveRequests.leavePolicy',
            'attendanceRecords',
            'custodyAssignments.custodyItem',
        ]);

        $events = [];

        if ($profile->hired_on) {
            $events[] = [
                'at' => $profile->hired_on->toDateString().' 00:00:00',
                'kind' => 'hire',
                'title' => __('Hired'),
                'detail' => $profile->position?->title
                    ? __('Joined as :title', ['title' => $profile->position->title])
                    : __('Employment started'),
            ];
        }

        foreach ($profile->contracts as $contract) {
            $events[] = [
                'at' => $contract->starts_on->toDateString().' 00:00:00',
                'kind' => 'contract',
                'title' => __('Contract started'),
                'detail' => trim(($contract->title ?: $contract->contract_type->label())
                    .' · '.($contract->starts_on->toDateString())
                    .($contract->ends_on ? ' → '.$contract->ends_on->toDateString() : '')),
            ];
        }

        foreach ($profile->documents as $document) {
            $events[] = [
                'at' => optional($document->created_at)?->toDateTimeString() ?? now()->toDateTimeString(),
                'kind' => 'document',
                'title' => __('Document filed'),
                'detail' => trim($document->title.($document->category ? ' ('.$document->category.')' : '')),
            ];
        }

        foreach ($profile->custodyAssignments as $assignment) {
            $events[] = [
                'at' => $assignment->assigned_on->toDateString().' 00:00:00',
                'kind' => 'custody',
                'title' => __('Custody assigned'),
                'detail' => $assignment->custodyItem?->name,
            ];

            if ($assignment->status === CustodyAssignmentStatus::Returned && $assignment->returned_on) {
                $events[] = [
                    'at' => $assignment->returned_on->toDateString().' 12:00:00',
                    'kind' => 'custody_return',
                    'title' => __('Custody returned'),
                    'detail' => $assignment->custodyItem?->name,
                ];
            }
        }

        foreach ($profile->leaveRequests as $request) {
            $events[] = [
                'at' => $request->starts_on->toDateString().' 00:00:00',
                'kind' => 'leave',
                'title' => __('Leave: :status', ['status' => $request->status->label()]),
                'detail' => trim(($request->leavePolicy?->name ?? '')
                    .' · '.$request->starts_on->toDateString()
                    .' → '.$request->ends_on->toDateString()
                    .' ('.$request->days.' '.__('days').')'),
            ];
        }

        // Recent attendance sample (last 10) so the journey stays readable.
        foreach ($profile->attendanceRecords->sortByDesc('worked_on')->take(10) as $record) {
            $in = $record->check_in ? (string) $record->check_in : '—';
            $out = $record->check_out ? (string) $record->check_out : '—';
            $events[] = [
                'at' => $record->worked_on->toDateString().' '.($record->check_in ?: '00:00:00'),
                'kind' => 'attendance',
                'title' => __('Attendance'),
                'detail' => $record->worked_on->toDateString()
                    .' · '.__('In').' '.$in
                    .' · '.__('Out').' '.$out
                    .' · '.$record->status->label(),
            ];
        }

        if ($profile->terminated_on) {
            $events[] = [
                'at' => $profile->terminated_on->toDateString().' 23:59:59',
                'kind' => 'terminate',
                'title' => __('Employment ended'),
                'detail' => null,
            ];
        }

        usort($events, function (array $a, array $b): int {
            return CarbonImmutable::parse($a['at']) <=> CarbonImmutable::parse($b['at']);
        });

        return array_values($events);
    }
}
