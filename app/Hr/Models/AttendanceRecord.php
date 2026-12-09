<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\AttendanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceRecord extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_attendance_records';

    protected $fillable = [
        'company_id',
        'employee_profile_id',
        'worked_on',
        'check_in',
        'check_out',
        'status',
        'late_minutes',
        'early_leave_minutes',
        'worked_hours',
        'notes',
    ];

    /**
     * @return BelongsTo<EmployeeProfile, $this>
     */
    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    public function checkInLabel(): string
    {
        return $this->check_in
            ? $this->worked_on->toDateString().' '.$this->formatTime((string) $this->check_in)
            : '—';
    }

    public function checkOutLabel(): string
    {
        return $this->check_out
            ? $this->worked_on->toDateString().' '.$this->formatTime((string) $this->check_out)
            : '—';
    }

    private function formatTime(string $time): string
    {
        return strlen($time) >= 5 ? substr($time, 0, 5) : $time;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'worked_on' => 'date',
            'status' => AttendanceStatus::class,
            'late_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'worked_hours' => 'decimal:2',
        ];
    }
}
