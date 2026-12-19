<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Services\OpeningBalances\OpeningBalanceDetail;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The anchor for the post-setup Opening Balances workspace (one per company).
 * The conversion date, unposted targets and details share one write lock.
 * The journal pointer is set only by the one-way finalization transaction.
 */
#[Fillable([
    'company_id', 'as_of_date', 'status', 'journal_entry_id',
    'applied_at', 'apply_error', 'created_by_user_id',
])]
class OpeningBalanceState extends Model
{
    use BelongsToCompany;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FINALIZED = 'finalized';

    public const SEALED = 'Opening balances are finalized and cannot be reopened or changed.';

    public const LEGACY = 'Existing opening postings detected. This workspace is read-only. Review the targets against the posted balances before making any separate corrections.';

    protected static function booted(): void
    {
        $guard = static function (self $state): void {
            $stored = self::withoutGlobalScopes()->findOrFail($state->getRawOriginal('id'));
            if ($stored->isFinalized() || $stored->journal_entry_id !== null || $stored->applied_at !== null) {
                throw new RuntimeException($stored->isFinalized() ? self::SEALED : self::LEGACY);
            }
        };
        static::updating($guard);
        static::deleting($guard);
    }

    /** @return HasMany<OpeningBalanceDetail, $this> */
    public function details(): HasMany
    {
        return $this->hasMany(OpeningBalanceDetail::class);
    }

    /** Also catch orphaned pointers and legacy workspaces with only detail postings. */
    public function readOnlyReason(): ?string
    {
        if ($this->isFinalized()) {
            return self::SEALED;
        }

        if (($this->status ?? self::STATUS_ACTIVE) !== self::STATUS_ACTIVE
            || $this->journal_entry_id !== null || $this->applied_at !== null
            || JournalEntry::withoutGlobalScopes()->where('company_id', $this->company_id)
                ->where('source_type', self::class)->exists()) {
            return self::LEGACY;
        }

        foreach ([Invoice::class, CreditMemo::class, Bill::class, VendorCredit::class, Cheque::class, Deposit::class] as $model) {
            if ($model::withoutGlobalScopes()->where('company_id', $this->company_id)
                ->where('is_opening_balance', true)->exists()) {
                return self::LEGACY;
            }
        }

        return null;
    }

    /** Serialize CSV imports, individual edits and finalization on the same fresh records. */
    public function withDraft(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            if (app()->bound('current_company') && (int) app('current_company')->id !== (int) $this->company_id) {
                throw new RuntimeException('Opening balances belong to a different company.');
            }
            $company = Company::query()->lockForUpdate()->findOrFail($this->company_id);
            $draft = self::withoutGlobalScopes()->where('company_id', $company->id)
                ->lockForUpdate()->findOrFail($this->id);
            $draft->setRelation('company', $company);
            if ($reason = $draft->readOnlyReason()) {
                throw new RuntimeException($reason);
            }

            return $operation($draft);
        });
    }

    /**
     * @return HasMany<OpeningBalanceRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(OpeningBalanceRow::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function isFinalized(): bool
    {
        return $this->status === self::STATUS_FINALIZED;
    }

    public function asOf(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->as_of_date);
    }

    public static function for(Company $company): ?self
    {
        return self::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->first();
    }

    /**
     * The most recent fiscal year-end on or before today — the standard
     * accountant conversion date (mirrors the QuickBooks wizard's default).
     */
    public static function defaultAsOfDate(Company $company): CarbonImmutable
    {
        $today = $company->currentDateTime()->startOfDay();
        $fyStart = $today->setDate($today->year, (int) ($company->fiscal_year_start_month ?? 1), 1);

        if ($fyStart->greaterThan($today)) {
            $fyStart = $fyStart->subYear();
        }

        return $fyStart->subDay();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'as_of_date' => 'date:Y-m-d',
            'applied_at' => 'datetime',
        ];
    }
}
