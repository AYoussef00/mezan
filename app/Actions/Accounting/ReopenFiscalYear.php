<?php

namespace App\Actions\Accounting;

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\User;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Reopen the latest closed fiscal year by reversing its close entry and
 * restoring the lock the close replaced, unless a later lock is already in place.
 */
class ReopenFiscalYear
{
    public function __construct(
        protected JournalPoster $poster,
        protected AccountingAuditRecorder $auditRecorder,
    ) {}

    public function handle(Company $company, User $user, string $fiscalYearStart, string $password): FiscalYearClose
    {
        $this->assertActor($company, $user, $password);

        $start = CarbonImmutable::parse($fiscalYearStart)->toDateString();

        return DB::transaction(function () use ($company, $user, $start) {
            $company = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            $close = FiscalYearClose::query()
                ->where('company_id', $company->id)
                ->whereDate('fiscal_year_start', $start)
                ->first();

            if ($close === null || ! $close->isClosed()) {
                throw ValidationException::withMessages([
                    'fiscalYearStart' => __('This fiscal year is not closed.'),
                ]);
            }

            $laterClosed = FiscalYearClose::query()
                ->where('company_id', $company->id)
                ->whereDate('fiscal_year_start', '>', $start)
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            if ($laterClosed) {
                throw ValidationException::withMessages([
                    'fiscalYearStart' => __('Reopen the later closed fiscal year first.'),
                ]);
            }

            $journal = $close->journal_entry_id
                ? $close->journalEntry()->withoutGlobalScopes()->first()
                : null;

            if ($journal !== null && $journal->isPosted() && ! $journal->isVoided()) {
                $this->poster->voidYearEndClose(
                    $journal,
                    CarbonImmutable::parse($close->fiscal_year_end),
                    __('Reopen fiscal year :start', ['start' => $start]),
                );
            }

            $this->restoreLock($company, $close);

            $close->forceFill([
                'reopened_at' => now(),
                'reopened_by_user_id' => $user->id,
            ])->save();

            $this->auditRecorder->record(
                (int) $company->id,
                AuditAction::FiscalYearReopened,
                $close->fresh(),
                [
                    'fiscal_year_start' => $close->fiscal_year_start->toDateString(),
                    'fiscal_year_end' => $close->fiscal_year_end->toDateString(),
                    'journal_entry_id' => $close->journal_entry_id,
                    'lock_date' => $company->fresh()->lock_date?->toDateString(),
                ],
                $journal?->fresh(),
            );

            return $close->fresh();
        });
    }

    private function assertActor(Company $company, User $user, string $password): void
    {
        $role = $user->companyRole($company);

        if (! in_array($role, [CompanyRole::Owner, CompanyRole::Admin], true)) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('Only an owner or admin can reopen a fiscal year.'),
            ]);
        }

        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => __('The password is incorrect.'),
            ]);
        }
    }

    private function restoreLock(Company $company, FiscalYearClose $close): void
    {
        if (! $close->lock_advanced) {
            return;
        }

        $yearEnd = CarbonImmutable::parse($close->fiscal_year_end)->toDateString();
        $current = $company->lock_date?->toDateString();

        if ($current !== $yearEnd) {
            return;
        }

        $previousDate = $close->previous_lock_date?->toDateString();
        $previousMode = $close->previous_lock_mode ?? PeriodLockMode::Block;
        $hardThrough = $company->hardLockThrough(exceptFiscalYearStart: $close->fiscal_year_start->toDateString());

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
                'to_mode' => $previousMode?->value,
                'reason' => 'fiscal_year_reopen',
            ],
        );
    }
}
