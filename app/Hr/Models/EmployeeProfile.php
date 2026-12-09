<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeProfile extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_employee_profiles';

    protected $fillable = [
        'company_id',
        'contact_id',
        'department_id',
        'position_id',
        'manager_contact_id',
        'employee_number',
        'employment_status',
        'work_location',
        'hired_on',
        'terminated_on',
        'notes',
        'work_email',
        'personal_email',
        'mobile_phone',
        'work_phone',
        'emergency_contact_name',
        'emergency_contact_phone',
        'national_id',
        'id_document_type',
        'id_expires_on',
        'passport_number',
        'passport_expires_on',
        'iban',
        'bank_name',
        'date_of_birth',
    ];

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /**
     * @return BelongsTo<Position, $this>
     */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'manager_contact_id');
    }

    /**
     * @return HasMany<Contract, $this>
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class, 'employee_profile_id');
    }

    /**
     * @return HasMany<LeaveBalance, $this>
     */
    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class, 'employee_profile_id');
    }

    /**
     * @return HasMany<LeaveRequest, $this>
     */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'employee_profile_id');
    }

    /**
     * @return HasMany<AttendanceRecord, $this>
     */
    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'employee_profile_id');
    }

    /**
     * @return HasMany<CustodyAssignment, $this>
     */
    public function custodyAssignments(): HasMany
    {
        return $this->hasMany(CustodyAssignment::class, 'employee_profile_id');
    }

    /**
     * @return HasMany<EmployeeDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class, 'employee_profile_id');
    }

    /**
     * @return HasMany<PayRunLine, $this>
     */
    public function payRunLines(): HasMany
    {
        return $this->hasMany(PayRunLine::class, 'employee_profile_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'employment_status' => EmploymentStatus::class,
            'id_document_type' => IdDocumentType::class,
            'hired_on' => 'date',
            'terminated_on' => 'date',
            'id_expires_on' => 'date',
            'passport_expires_on' => 'date',
            'date_of_birth' => 'date',
        ];
    }
}
