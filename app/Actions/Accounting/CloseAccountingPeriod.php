<?php

namespace App\Actions\Accounting;

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Models\AccountingPeriodClose;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Close one completed calendar month: record the close and lock the books
 * through the month-end date. Months close in order, and a closed month
 * cannot be posted into until it is reopened.
 */
class CloseAccountingPeriod
{
    public function __construct(
        protected ReportCalculator $calculator,
        protected AccountingAuditRecorder $auditRecorder,
    ) {}

    public function handle(Company $company, User $user, string $periodStart, string $password): AccountingPeriodClose
    {
        $this->assertActor($company, $user, $password);

        $start = CarbonImmutable::parse($periodStart)->startOfDay();

        if ($start->day !== 1) {
            throw ValidationException::withMessages([
                'periodStart' => __('That date is not the start of an accounting period.'),
            ]);
        }

        $end = $start->endOfMonth()->startOfDay();

        return DB::transaction(function () use ($company, $user, $start, $end) {
            $company = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            $this->assertCloseable($company, $start, $end);

            $close = AccountingPeriodClose::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'period_start' => $start->toDateString(),
                ],
                [
                    'period_end' => $end->toDateString(),
                    'closed_by_user_id' => $user->id,
                    'closed_at' => now(),
                    'reopened_by_user_id' => null,
                    'reopened_at' => null,
                    'previous_lock_date' => $company->lock_date?->toDateString(),
                    'previous_lock_mode' => $company->lock_date !== null ? $company->getRawOriginal('lock_mode') : null,
                    'lock_advanced' => false,
                ],
            );

            $lockAdvanced = $this->advanceLock($company, $end);
            $close->forceFill(['lock_advanced' => $lockAdvanced])->save();

            $this->auditRecorder->record(
                (int) $company->id,
                AuditAction::PeriodClosed,
                $close->fresh(),
                [
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'lock_advanced' => $lockAdvanced,
                    'lock_date' => $company->fresh()->lock_date?->toDateString(),
                ],
            );

            return $close->fresh();
        });
    }

    private function assertActor(Company $company, User $user, string $password): void
    {
        $role = $user->companyRole($company);

        if (! in_array($role, [CompanyRole::Owner, CompanyRole::Admin], true)) {
            throw ValidationException::withMessages([
                'periodStart' => __('Only an owner or admin can close an accounting period.'),
            ]);
        }

        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => __('The password is incorrect.'),
            ]);
        }
    }

    private function assertCloseable(Company $company, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $today = $company->currentDateTime()->startOfDay();

        if ($end->greaterThanOrEqualTo($today)) {
            throw ValidationException::withMessages([
                'periodStart' => __('Only a completed accounting period can be closed.'),
            ]);
        }

        $existing = AccountingPeriodClose::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereDate('period_start', $start->toDateString())
            ->first();

        if ($existing?->isClosed()) {
            throw ValidationException::withMessages([
                'periodStart' => __('This accounting period is already closed.'),
            ]);
        }

        $yearStart = $this->calculator->fiscalYearStart($company, $start);
        $yearClosed = FiscalYearClose::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereDate('fiscal_year_start', $yearStart->toDateString())
            ->whereNull('reopened_at')
            ->whereNotNull('closed_at')
            ->exists();

        if ($yearClosed) {
            throw ValidationException::withMessages([
                'periodStart' => __('This fiscal year is already closed. Reopen the year before changing its periods.'),
            ]);
        }

        $earlierOpen = $this->earlierUnclosedPeriod($company, $start);

        if ($earlierOpen !== null) {
            throw ValidationException::withMessages([
                'periodStart' => __('Close :period first. Accounting periods close in order.', [
                    'period' => $earlierOpen,
                ]),
            ]);
        }

        $drafts = JournalEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_posted', false)
            ->whereBetween('entry_date', [$start->toDateString(), $end->toDateString()])
            ->exists();

        if ($drafts) {
            throw ValidationException::withMessages([
                'periodStart' => __('Post or delete the draft journal entries in this period before closing it.'),
            ]);
        }
    }

    private function earlierUnclosedPeriod(Company $company, CarbonImmutable $start): ?string
    {
        $first = JournalEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_posted', true)
            ->min('entry_date');

        if ($first === null) {
            return null;
        }

        $cursor = CarbonImmutable::parse($first)->startOfMonth();

        while ($cursor->lessThan($start)) {
            $closed = AccountingPeriodClose::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('period_start', $cursor->toDateString())
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            $yearStart = $this->calculator->fiscalYearStart($company, $cursor);
            $yearClosed = FiscalYearClose::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('fiscal_year_start', $yearStart->toDateString())
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            if (! $closed && ! $yearClosed) {
                return $cursor->toDateString();
            }

            $cursor = $cursor->addMonth();
        }

        return null;
    }

    private function advanceLock(Company $company, CarbonImmutable $end): bool
    {
        $current = $company->lock_date !== null
            ? CarbonImmutable::parse($company->lock_date)->startOfDay()
            : null;

        $previousDate = $company->lock_date?->toDateString();
        $previousMode = $company->lock_date !== null ? $company->lockMode() : null;

        if ($current !== null && $current->greaterThan($end)) {
            if ($company->getRawOriginal('lock_mode') !== PeriodLockMode::Block->value) {
                $company->update(['lock_mode' => PeriodLockMode::Block]);
                $this->auditRecorder->record(
                    (int) $company->id,
                    AuditAction::PeriodLockChanged,
                    $company,
                    [
                        'from' => $previousDate,
                        'to' => $previousDate,
                        'from_mode' => $previousMode?->value,
                        'to_mode' => PeriodLockMode::Block->value,
                        'reason' => 'accounting_period_close',
                    ],
                );
            }

            return false;
        }

        $company->update([
            'lock_date' => $end->toDateString(),
            'lock_mode' => PeriodLockMode::Block,
        ]);

        $this->auditRecorder->record(
            (int) $company->id,
            AuditAction::PeriodLockChanged,
            $company,
            [
                'from' => $previousDate,
                'to' => $end->toDateString(),
                'from_mode' => $previousMode?->value,
                'to_mode' => PeriodLockMode::Block->value,
                'reason' => 'accounting_period_close',
            ],
        );

        return true;
    }
}
