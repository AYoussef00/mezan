<?php

namespace App\Actions\Accounting;

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Models\Account;
use App\Models\AccountingPeriodClose;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\SystemAccountProvisioner;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Close a completed fiscal year: post one journal that zeros that year's
 * income and expense activity into retained earnings (or unrestricted net
 * assets), then lock the books through the year-end date.
 */
class CloseFiscalYear
{
    public function __construct(
        protected ReportCalculator $calculator,
        protected JournalPoster $poster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
    ) {}

    public function handle(Company $company, User $user, string $fiscalYearStart, string $password): FiscalYearClose
    {
        $this->assertActor($company, $user, $password);

        $start = CarbonImmutable::parse($fiscalYearStart)->startOfDay();
        $expectedStart = $this->calculator->fiscalYearStart($company, $start);

        if (! $start->equalTo($expectedStart)) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('That date is not the start of a fiscal year.'),
            ]);
        }

        $end = $this->calculator->fiscalYearEnd($company, $start);

        return DB::transaction(function () use ($company, $user, $start, $end) {
            $company = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            $this->assertCloseable($company, $start, $end);

            $equity = $this->equityAccount($company);
            $lines = $this->closingLines($company, $start, $end, $equity);

            $close = FiscalYearClose::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'fiscal_year_start' => $start->toDateString(),
                ],
                [
                    'fiscal_year_end' => $end->toDateString(),
                    'journal_entry_id' => null,
                    'closed_by_user_id' => $user->id,
                    'closed_at' => now(),
                    'reopened_by_user_id' => null,
                    'reopened_at' => null,
                    'previous_lock_date' => $company->lock_date?->toDateString(),
                    'previous_lock_mode' => $company->lock_date !== null ? $company->lockMode()->value : null,
                    'lock_advanced' => false,
                ],
            );

            $journal = null;

            if ($lines !== []) {
                $journal = JournalEntry::query()->create([
                    'company_id' => $company->id,
                    'entry_no' => $this->entryNumbers->next($company),
                    'entry_date' => $end->toDateString(),
                    'memo' => __('Year-end close :start to :end', [
                        'start' => $start->toDateString(),
                        'end' => $end->toDateString(),
                    ]),
                    'source_type' => FiscalYearClose::class,
                    'source_id' => $close->id,
                ]);

                foreach ($lines as $index => $line) {
                    $journal->lines()->create($line + ['line_order' => $index]);
                }

                $journal = $this->poster->postYearEndClose($journal->fresh(['lines']));
                $close->forceFill(['journal_entry_id' => $journal->id])->save();
            }

            $lockAdvanced = $this->advanceLock($company, $end);
            $close->forceFill(['lock_advanced' => $lockAdvanced])->save();

            $this->auditRecorder->record(
                (int) $company->id,
                AuditAction::FiscalYearClosed,
                $close->fresh(),
                [
                    'fiscal_year_start' => $start->toDateString(),
                    'fiscal_year_end' => $end->toDateString(),
                    'journal_entry_id' => $journal?->id,
                    'lock_advanced' => $lockAdvanced,
                    'lock_date' => $company->fresh()->lock_date?->toDateString(),
                ],
                $journal,
            );

            return $close->fresh(['journalEntry']);
        });
    }

    private function assertActor(Company $company, User $user, string $password): void
    {
        $role = $user->companyRole($company);

        if (! in_array($role, [CompanyRole::Owner, CompanyRole::Admin], true)) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('Only an owner or admin can close a fiscal year.'),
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
                'fiscalYearStart' => __('Only a completed fiscal year can be closed.'),
            ]);
        }

        $existing = FiscalYearClose::query()
            ->where('company_id', $company->id)
            ->whereDate('fiscal_year_start', $start->toDateString())
            ->first();

        if ($existing?->isClosed()) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('This fiscal year is already closed.'),
            ]);
        }

        $earlierOpen = $this->earlierUnclosedYear($company, $start);

        if ($earlierOpen !== null) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('Close :year first. Fiscal years close in order.', [
                    'year' => $earlierOpen,
                ]),
            ]);
        }

        $drafts = JournalEntry::query()
            ->where('company_id', $company->id)
            ->where('is_posted', false)
            ->whereBetween('entry_date', [$start->toDateString(), $end->toDateString()])
            ->exists();

        if ($drafts) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('Post or delete the draft journal entries in this fiscal year before closing it.'),
            ]);
        }

        $openPeriod = $this->firstUnclosedPeriod($company, $start, $end);

        if ($openPeriod !== null) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('Close accounting period :period before closing the fiscal year.', [
                    'period' => $openPeriod,
                ]),
            ]);
        }

        if ($this->equityAccount($company) === null) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => $this->missingEquityMessage($company),
            ]);
        }

        $priorEnd = $start->subDay();
        if ($this->profitAndLossBalance($company, $priorEnd) !== 0 && $this->hasEarlierProfitAndLoss($company, $start)) {
            throw ValidationException::withMessages([
                'fiscalYearStart' => __('An earlier fiscal year still has open income or expense balances.'),
            ]);
        }
    }

    private function earlierUnclosedYear(Company $company, CarbonImmutable $start): ?string
    {
        $first = $this->firstActivityDate($company);

        if ($first === null) {
            return null;
        }

        $cursor = $this->calculator->fiscalYearStart($company, $first);

        while ($cursor->lessThan($start)) {
            $closed = FiscalYearClose::query()
                ->where('company_id', $company->id)
                ->whereDate('fiscal_year_start', $cursor->toDateString())
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            if (! $closed) {
                return $cursor->toDateString();
            }

            $cursor = $cursor->addYear();
        }

        return null;
    }

    private function firstUnclosedPeriod(Company $company, CarbonImmutable $start, CarbonImmutable $end): ?string
    {
        $first = JournalEntry::query()
            ->where('company_id', $company->id)
            ->where('is_posted', true)
            ->whereBetween('entry_date', [$start->toDateString(), $end->toDateString()])
            ->min('entry_date');

        if ($first === null) {
            return null;
        }

        $cursor = CarbonImmutable::parse($first)->startOfMonth();
        $last = $end->startOfMonth();

        while ($cursor->lessThanOrEqualTo($last)) {
            $closed = AccountingPeriodClose::query()
                ->where('company_id', $company->id)
                ->whereDate('period_start', $cursor->toDateString())
                ->whereNull('reopened_at')
                ->whereNotNull('closed_at')
                ->exists();

            if (! $closed) {
                return $cursor->toDateString();
            }

            $cursor = $cursor->addMonth();
        }

        return null;
    }

    private function firstActivityDate(Company $company): ?CarbonImmutable
    {
        $date = JournalEntry::query()
            ->where('company_id', $company->id)
            ->where('is_posted', true)
            ->min('entry_date');

        return $date ? CarbonImmutable::parse($date) : null;
    }

    private function hasEarlierProfitAndLoss(Company $company, CarbonImmutable $start): bool
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('type', [AccountType::Income->value, AccountType::Expense->value])
            ->whereHas('journalLines', fn ($query) => $query
                ->where('is_posted', true)
                ->where('entry_date', '<', $start->toDateString()))
            ->exists();
    }

    private function profitAndLossBalance(Company $company, CarbonImmutable $asOf): int
    {
        $income = $this->calculator->totalForTypeAsOf($company, AccountType::Income, $asOf);
        $expense = $this->calculator->totalForTypeAsOf($company, AccountType::Expense, $asOf);

        return $income - $expense;
    }

    private function equityAccount(Company $company): ?Account
    {
        $subtype = $company->organization_type?->isNonProfit()
            ? AccountSubtype::UnrestrictedNetAssets
            : AccountSubtype::RetainedEarnings;

        $account = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('subtype', $subtype->value)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first();

        if ($account === null && $subtype === AccountSubtype::RetainedEarnings) {
            return app(SystemAccountProvisioner::class)->ensure($company, $subtype);
        }

        return $account;
    }

    private function missingEquityMessage(Company $company): string
    {
        return $company->organization_type?->isNonProfit()
            ? __('Add an unrestricted net assets account before closing the fiscal year.')
            : __('Add a retained earnings account before closing the fiscal year.');
    }

    /**
     * @return list<array{account_id: int, debit_cents: int, credit_cents: int, memo: string}>
     */
    private function closingLines(Company $company, CarbonImmutable $start, CarbonImmutable $end, ?Account $equity): array
    {
        if ($equity === null) {
            return [];
        }

        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('type', [AccountType::Income->value, AccountType::Expense->value])
            ->orderBy('code')
            ->get();

        $lines = [];
        $equityRaw = 0;

        foreach ($accounts as $account) {
            $raw = $this->calculator->rawPeriodChange($account, $start, $end);

            if ($raw === 0) {
                continue;
            }

            // Zero the account: a debit balance is credited, a credit balance debited.
            $lines[] = [
                'account_id' => $account->id,
                'debit_cents' => $raw < 0 ? -$raw : 0,
                'credit_cents' => $raw > 0 ? $raw : 0,
                'memo' => __('Year-end close'),
            ];

            $equityRaw += $raw;
        }

        if ($lines === []) {
            return [];
        }

        $lines[] = [
            'account_id' => $equity->id,
            'debit_cents' => $equityRaw > 0 ? $equityRaw : 0,
            'credit_cents' => $equityRaw < 0 ? -$equityRaw : 0,
            'memo' => __('Year-end close'),
        ];

        return $lines;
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
                        'reason' => 'fiscal_year_close',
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
                'reason' => 'fiscal_year_close',
            ],
        );

        return true;
    }
}
