<?php

namespace App\Services\Migration;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/**
 * After a migration, a control-account journal line can be left without a contact even though
 * the document it belongs to has one — the GL replay tags lines by name match, while document
 * reconstruction resolves the customer/vendor separately, so the two can disagree. That makes a
 * customer's GL-driven AR/AP Statement disagree with their aging.
 *
 * Report those missing links for review. Attribution is part of posted
 * history, even where a document suggests an unambiguous match.
 */
class ContactLinkBackfiller
{
    /**
     * Source document type => [control-account subtype to tag, that document's table].
     *
     * @var array<class-string, array{0: AccountSubtype, 1: string}>
     */
    private const DOCUMENT_CONTROL = [
        Invoice::class => [AccountSubtype::AccountsReceivable, 'invoices'],
        CustomerReceipt::class => [AccountSubtype::AccountsReceivable, 'customer_receipts'],
        CreditMemo::class => [AccountSubtype::AccountsReceivable, 'credit_memos'],
        Bill::class => [AccountSubtype::AccountsPayable, 'bills'],
        BillPayment::class => [AccountSubtype::AccountsPayable, 'bill_payments'],
    ];

    /**
     * @return array{updated: int, skipped: int}
     */
    public function backfill(int $companyId): array
    {
        $accountIdsBySubtype = [];

        foreach ([AccountSubtype::AccountsReceivable, AccountSubtype::AccountsPayable] as $subtype) {
            $accountIdsBySubtype[$subtype->value] = Account::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('subtype', $subtype->value)
                ->pluck('id')
                ->all();
        }

        $skipped = 0;

        foreach (self::DOCUMENT_CONTROL as $sourceType => [$subtype, $table]) {
            $accountIds = $accountIdsBySubtype[$subtype->value];

            if ($accountIds === []) {
                continue;
            }

            $skipped += DB::table('journal_lines as l')
                ->join('journal_entries as je', 'je.id', '=', 'l.journal_entry_id')
                ->join("{$table} as d", 'd.id', '=', 'je.source_id')
                ->where('je.company_id', $companyId)->where('d.company_id', $companyId)
                ->where('je.source_type', $sourceType)
                ->whereIn('l.account_id', $accountIds)
                ->whereNull('l.contact_id')->whereNotNull('d.contact_id')
                ->count();
        }

        return ['updated' => 0, 'skipped' => $skipped];
    }
}
