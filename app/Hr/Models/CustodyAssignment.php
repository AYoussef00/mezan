<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\CustodyAssignmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustodyAssignment extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_custody_assignments';

    protected $fillable = [
        'company_id',
        'custody_item_id',
        'employee_profile_id',
        'assigned_on',
        'returned_on',
        'status',
        'acknowledgment',
        'notes',
    ];

    /**
     * @return BelongsTo<CustodyItem, $this>
     */
    public function custodyItem(): BelongsTo
    {
        return $this->belongsTo(CustodyItem::class, 'custody_item_id');
    }

    /**
     * @return BelongsTo<EmployeeProfile, $this>
     */
    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'assigned_on' => 'date',
            'returned_on' => 'date',
            'status' => CustodyAssignmentStatus::class,
        ];
    }
}
