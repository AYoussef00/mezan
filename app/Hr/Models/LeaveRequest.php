<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\LeaveRequestStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveRequest extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_leave_requests';

    protected $fillable = [
        'company_id',
        'employee_profile_id',
        'leave_policy_id',
        'starts_on',
        'ends_on',
        'days',
        'status',
        'reason',
        'decided_by',
        'decided_at',
        'decision_note',
    ];

    /**
     * @return BelongsTo<EmployeeProfile, $this>
     */
    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    /**
     * @return BelongsTo<LeavePolicy, $this>
     */
    public function leavePolicy(): BelongsTo
    {
        return $this->belongsTo(LeavePolicy::class, 'leave_policy_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'days' => 'decimal:2',
            'status' => LeaveRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
