<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\ContractType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Contract extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_contracts';

    protected $fillable = [
        'company_id',
        'employee_profile_id',
        'contract_type',
        'title',
        'starts_on',
        'ends_on',
        'probation_ends_on',
        'salary_cents',
        'housing_allowance_cents',
        'transport_allowance_cents',
        'other_allowance_cents',
        'currency',
        'is_active',
        'notes',
    ];

    /**
     * @return BelongsTo<EmployeeProfile, $this>
     */
    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    public function monthlyTotalCents(): int
    {
        return (int) $this->salary_cents
            + (int) $this->housing_allowance_cents
            + (int) $this->transport_allowance_cents
            + (int) $this->other_allowance_cents;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'contract_type' => ContractType::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'probation_ends_on' => 'date',
            'salary_cents' => 'integer',
            'housing_allowance_cents' => 'integer',
            'transport_allowance_cents' => 'integer',
            'other_allowance_cents' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
