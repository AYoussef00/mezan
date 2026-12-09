<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeavePolicy extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_leave_policies';

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'annual_days',
        'is_paid',
        'is_active',
    ];

    /**
     * @return HasMany<LeaveBalance, $this>
     */
    public function balances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class, 'leave_policy_id');
    }

    /**
     * @return HasMany<LeaveRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'leave_policy_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'annual_days' => 'integer',
            'is_paid' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
