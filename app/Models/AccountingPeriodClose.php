<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\PeriodLockMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One calendar month's close record. A month is closed while reopened_at is null.
 * Reopening keeps the row so the same month can be closed again.
 */
#[Fillable([
    'company_id',
    'period_start',
    'period_end',
    'closed_by_user_id',
    'closed_at',
    'reopened_by_user_id',
    'reopened_at',
    'previous_lock_date',
    'previous_lock_mode',
    'lock_advanced',
])]
class AccountingPeriodClose extends Model
{
    use BelongsToCompany;

    public function isClosed(): bool
    {
        return $this->reopened_at === null && $this->closed_at !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'previous_lock_date' => 'date:Y-m-d',
            'previous_lock_mode' => PeriodLockMode::class,
            'lock_advanced' => 'boolean',
        ];
    }
}
