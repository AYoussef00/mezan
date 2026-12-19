<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\Posting\PostedRecordLockedException;
use Illuminate\Support\Facades\DB;

final class PostedLedger
{
    /** Include deleted rows, source links, applications and line identities, not just net amounts. */
    public static function snapshot(): array
    {
        $rows = [];
        foreach ([
            'invoices', 'invoice_lines', 'customer_receipts', 'receipt_applications',
            'sales_receipts', 'sales_receipt_lines', 'credit_memos', 'credit_memo_lines',
            'bills', 'bill_lines', 'bill_payments', 'bill_payment_applications',
            'vendor_credits', 'vendor_credit_lines', 'cheques', 'cheque_lines',
            'deposits', 'deposit_lines', 'stock_movements',
            'journal_entries', 'journal_lines', 'accounting_audit_logs',
        ] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        $rows['balances'] = DB::table('accounts')->orderBy('id')->pluck('balance_cents', 'id')->all();
        $rows['contacts'] = DB::table('contacts')->orderBy('id')
            ->get(['id', 'ar_balance_cents', 'ap_balance_cents'])->map(fn ($row) => (array) $row)->all();

        return $rows;
    }

    public static function assertLocked(callable $attempt): void
    {
        $before = self::snapshot();
        expect($attempt)->toThrow(PostedRecordLockedException::class);
        expect(self::snapshot())->toBe($before);
    }

    public static function assertConflict(callable $request): void
    {
        $before = self::snapshot();
        $request()->assertConflict();
        expect(self::snapshot())->toBe($before);
    }
}
