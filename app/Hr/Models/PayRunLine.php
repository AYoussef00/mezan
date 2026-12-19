<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayRunLine extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_pay_run_lines';

    protected $fillable = [
        'company_id',
        'pay_run_id',
        'employee_profile_id',
        'contract_id',
        'basic_cents',
        'housing_allowance_cents',
        'transport_allowance_cents',
        'other_allowance_cents',
        'gross_cents',
        'employee_gosi_cents',
        'employer_gosi_cents',
        'net_cents',
        'currency',
        'snapshot',
    ];

    /**
     * @return BelongsTo<PayRun, $this>
     */
    public function payRun(): BelongsTo
    {
        return $this->belongsTo(PayRun::class, 'pay_run_id');
    }

    /**
     * @return BelongsTo<EmployeeProfile, $this>
     */
    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    /**
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'basic_cents' => 'integer',
            'housing_allowance_cents' => 'integer',
            'transport_allowance_cents' => 'integer',
            'other_allowance_cents' => 'integer',
            'gross_cents' => 'integer',
            'employee_gosi_cents' => 'integer',
            'employer_gosi_cents' => 'integer',
            'net_cents' => 'integer',
            'snapshot' => 'array',
        ];
    }
}
