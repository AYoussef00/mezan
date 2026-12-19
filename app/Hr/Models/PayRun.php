<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Hr\Enums\PayRunStatus;
use App\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        'journal_entry_id',
        'payment_journal_entry_id',
        'bank_account_id',
        'posted_at',
        'paid_at',
    ];

    /**
     * @return HasMany<PayRunLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PayRunLine::class, 'pay_run_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function paymentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id');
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
            'posted_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }
}
