<?php

namespace Tests\Feature\Journal;

use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;

final class JournalSnapshot
{
    /** @return array<string, mixed> */
    public static function capture(): array
    {
        $company = app('current_company');
        $entries = JournalEntry::query()->orderBy('id')->get();
        $lines = JournalLine::query()->whereIn('journal_entry_id', $entries->modelKeys())->orderBy('id')->get();

        $reports = app(ReportCalculator::class);
        $start = CarbonImmutable::parse($entries->min('entry_date'))->startOfYear();
        $end = CarbonImmutable::parse($entries->max('entry_date'))->endOfYear();
        $ledger = $reports->generalLedgerAllAccounts($start, $end);
        $ledger['entries'] = $ledger['entries']->all();

        return [
            'headers' => $entries->map->getRawOriginal()->all(),
            'lines' => $lines->map->getRawOriginal()->all(),
            'posted' => $entries->where('is_posted', true)->count(),
            'audit' => AccountingAuditLog::query()->orderBy('sequence')->pluck('row_hash', 'sequence')->all(),
            'balances' => Account::query()->withTrashed()->orderBy('id')->pluck('balance_cents', 'id')->all(),
            'general_ledger' => $ledger,
            'trial_balance' => $reports->trialBalance($company, $end)->pluck('balance', 'account.id')->all(),
        ];
    }
}
