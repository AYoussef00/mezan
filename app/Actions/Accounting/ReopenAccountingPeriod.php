<?php

namespace App\Actions\Accounting;

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Models\AccountingPeriodClose;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\User;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Reopen the latest closed accounting period and restore the lock that close
 * replaced, unless a later lock or a closed fiscal year still covers it.
 */
class ReopenAccountingPeriod
{
    public function __construct(
        protected ReportCalculator $calculator,
        protected AccountingAuditRecorder $auditRecorder,
    ) {}

    public function handle(Company $company, User $user, string $periodStart, string $password): AccountingPeriodClose
    {
        $this->assertActor($company, $user, $password);

        $start = CarbonImmutable::parse($periodStart)->toDateString();

        return DB::transaction(function () use ($company, $user, $start) {
            $company = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            $close = AccountingPeriodClose::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('period_start', $start)
                ->first();

            if ($close === null || ! $close->isClosed()) {
                throw ValidationException::withMessages([
                    'periodStart' => __('This accounting period is not closed.'),
                ]);
            }

            $laterClosed = AccountingPeriodClose::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('period_start', '>', $start)
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            if ($laterClosed) {
                throw ValidationException::withMessages([
                    'periodStart' => __('Reopen the later closed accounting period first.'),
                ]);
            }

            $yearStart = $this->calculator->fiscalYearStart($company, CarbonImmutable::parse($start));
            $yearClosed = FiscalYearClose::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('fiscal_year_start', $yearStart->toDateString())
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            if ($yearClosed) {
                throw ValidationException::withMessages([
                    'periodStart' => __('Reopen the fiscal year before reopening its accounting periods.'),
                ]);
            }

            $this->restoreLock($company, $close);

            $close->forceFill([
                'reopened_at' => now(),
                'reopened_by_user_id' => $user->id,
            ])->save();

            $this->auditRecorder->record(
                (int) $company->id,
                AuditAction::PeriodReopened,
                $close->fresh(),
                [
                    'period_start' => $close->period_start->toDateString(),
                    'period_end' => $close->period_end->toDateString(),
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
                'periodStart' => __('Only an owner or admin can reopen an accounting period.'),
            ]);
        }

        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => __('The password is incorrect.'),
            ]);
        }
    }

    private function restoreLock(Company $company, AccountingPeriodClose $close): void
    {
        if (! $close->lock_advanced) {
            return;
        }

        $periodEnd = CarbonImmutable::parse($close->period_end)->toDateString();
        $current = $company->lock_date?->toDateString();

        if ($current !== $periodEnd) {
            return;
        }

        $previousDate = $close->previous_lock_date?->toDateString();
        $previousMode = $close->previous_lock_mode ?? PeriodLockMode::Block;
        $hardThrough = $company->hardLockThrough(exceptPeriodStart: $close->period_start->toDateString());

        if ($hardThrough !== null && ($previousDate === null || $previousDate < $hardThrough->toDateString())) {
            $previousDate = $hardThrough->toDateString();
            $previousMode = PeriodLockMode::Block;
        }

        $company->update([
            'lock_date' => $previousDate,
            'lock_mode' => $previousMode,
        ]);

        $this->auditRecorder->record(
            (int) $company->id,
            AuditAction::PeriodLockChanged,
            $company,
            [
                'from' => $current,
                'to' => $previousDate,
                'to_mode' => $previousMode->value,
                'reason' => 'accounting_period_reopen',
            ],
        );
    }
}
