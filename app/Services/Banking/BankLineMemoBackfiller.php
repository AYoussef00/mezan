<?php

namespace App\Services\Banking;

use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\PayrollRemittance;
use App\Models\SalesReceipt;
use App\Models\TaxReturnPayment;
use App\Models\Transfer;
use App\Support\Banking\BankLineMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Report legacy bare bank-side memos. These documents already have a journal
 * link, so their historical wording must be preserved even on a live upgrade.
 */
class BankLineMemoBackfiller
{
    /**
     * Source document => the column(s) naming the bank account its bank leg hits.
     * A transfer writes two, one per side.
     *
     * @var array<class-string<Model>, list<string>>
     */
    private const BANK_ACCOUNT_COLUMNS = [
        Deposit::class => ['bank_account_id'],
        Cheque::class => ['bank_account_id'],
        Expense::class => ['payment_account_id'],
        Transfer::class => ['from_account_id', 'to_account_id'],
        CustomerReceipt::class => ['deposit_to_account_id'],
        SalesReceipt::class => ['deposit_to_account_id'],
        BillPayment::class => ['paid_from_account_id'],
        TaxReturnPayment::class => ['bank_account_id'],
        PayrollRemittance::class => ['bank_account_id'],
    ];

    /**
     * @return array{updated: int, skipped: int}
     */
    public function backfill(int $companyId, bool $dryRun = false): array
    {
        $skipped = 0;

        foreach (self::BANK_ACCOUNT_COLUMNS as $sourceType => $columns) {
            $query = $sourceType::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereNotNull('journal_entry_id');

            $query->chunkById(200, function ($documents) use ($columns, &$skipped) {
                foreach ($documents as $document) {
                    $skipped += $this->countLegacyMemos($document, $columns);
                }
            });
        }

        return ['updated' => 0, 'skipped' => $skipped];
    }

    /**
     * @param  list<string>  $columns
     */
    private function countLegacyMemos(Deposit|Cheque|Expense|Transfer|CustomerReceipt|SalesReceipt|BillPayment|TaxReturnPayment|PayrollRemittance $document, array $columns): int
    {
        $label = BankLineMemo::labelFor($document);
        $memo = BankLineMemo::forSource($document);

        // No operator memo on the document — nothing to add.
        if ($label === null || $memo === null || $memo === $label) {
            return 0;
        }

        $accountIds = array_values(array_filter(array_map(
            fn (string $column): ?int => $document->{$column} === null ? null : (int) $document->{$column},
            $columns,
        )));

        if ($accountIds === []) {
            return 0;
        }

        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.company_id', $document->company_id)
            ->where('journal_entry_id', $document->journal_entry_id)
            ->whereIn('account_id', $accountIds)
            ->where('journal_lines.memo', $label)
            ->count();
    }
}
