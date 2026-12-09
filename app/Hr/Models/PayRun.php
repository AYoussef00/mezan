<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\PayRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayRun extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_pay_runs';

    protected $fillable = [
        'company_id',
        'period_start',
        'period_end',
        'pay_date',
        'status',
        'notes',
    ];

    /**
     * @return HasMany<PayRunLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PayRunLine::class, 'pay_run_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'pay_date' => 'date',
            'status' => PayRunStatus::class,
        ];
    }
}
