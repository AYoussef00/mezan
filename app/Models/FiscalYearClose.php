<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\PeriodLockMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fiscal year's close record. A year is closed while reopened_at is null.
 * Reopening keeps the row so the same year can be closed again.
 *
 * Journal entries sourced here are the year-end close and its reversal. They
 * are not editable from the general journal.
 */
#[Fillable([
    'company_id',
    'fiscal_year_start',
    'fiscal_year_end',
    'journal_entry_id',
    'closed_by_user_id',
    'closed_at',
    'reopened_by_user_id',
    'reopened_at',
    'previous_lock_date',
    'previous_lock_mode',
    'lock_advanced',
])]
class FiscalYearClose extends Model
{
    use BelongsToCompany;

    public function isClosed(): bool
    {
        return $this->reopened_at === null && $this->closed_at !== null;
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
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
            'fiscal_year_start' => 'date:Y-m-d',
            'fiscal_year_end' => 'date:Y-m-d',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'previous_lock_date' => 'date:Y-m-d',
            'previous_lock_mode' => PeriodLockMode::class,
            'lock_advanced' => 'boolean',
        ];
    }
}
