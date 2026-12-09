<?php

namespace App\Hr\Actions;

use App\Hr\Enums\AttendanceStatus;
use App\Hr\Models\AttendanceRecord;
use App\Hr\Models\EmployeeProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveAttendanceRecord
{
    /**
     * @param  array{
     *   employee_profile_id: int,
     *   worked_on: string,
     *   check_in?: ?string,
     *   check_out?: ?string,
     *   status?: string,
     *   notes?: ?string,
     *   expected_check_in?: ?string
     * }  $data
     */
    public function handle(array $data, ?AttendanceRecord $record = null): AttendanceRecord
    {
        return DB::transaction(function () use ($data, $record): AttendanceRecord {
            if (! EmployeeProfile::whereKey($data['employee_profile_id'])->exists()) {
                throw ValidationException::withMessages([
                    'employee_profile_id' => __('Select an HR employee profile.'),
                ]);
            }

            $status = AttendanceStatus::tryFrom((string) ($data['status'] ?? AttendanceStatus::Present->value))
                ?? AttendanceStatus::Present;

            $checkIn = filled($data['check_in'] ?? null) ? (string) $data['check_in'] : null;
            $checkOut = filled($data['check_out'] ?? null) ? (string) $data['check_out'] : null;
            $expectedIn = filled($data['expected_check_in'] ?? null) ? (string) $data['expected_check_in'] : '09:00';

            $workedHours = null;
            $lateMinutes = 0;
            $earlyLeaveMinutes = 0;

            if ($checkIn !== null && $checkOut !== null) {
                $in = CarbonImmutable::parse($data['worked_on'].' '.$checkIn);
                $out = CarbonImmutable::parse($data['worked_on'].' '.$checkOut);
                if ($out->lt($in)) {
                    $out = $out->addDay();
                }
                $workedHours = round($in->diffInMinutes($out) / 60, 2);

                $expected = CarbonImmutable::parse($data['worked_on'].' '.$expectedIn);
                if ($in->gt($expected)) {
                    $lateMinutes = (int) $expected->diffInMinutes($in);
                }

                $expectedOut = $expected->addHours(8);
                if ($out->lt($expectedOut)) {
                    $earlyLeaveMinutes = (int) $out->diffInMinutes($expectedOut);
                }
            }

            $record ??= AttendanceRecord::query()->firstOrNew([
                'employee_profile_id' => $data['employee_profile_id'],
                'worked_on' => $data['worked_on'],
            ]);

            $record->fill([
                'employee_profile_id' => $data['employee_profile_id'],
                'worked_on' => $data['worked_on'],
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'status' => $status,
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'worked_hours' => $workedHours,
                'notes' => $data['notes'] ?? null,
            ]);
            $record->save();

            return $record->fresh(['employeeProfile.contact']);
        });
    }
}
