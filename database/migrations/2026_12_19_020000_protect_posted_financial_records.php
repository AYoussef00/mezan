<?php

use App\Support\Database\PostedGuardTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Non-destructive write guards. Existing rows are not rewritten.
 * Initial posting stays legal: documents and journals are sealed from draft,
 * and journal lines are stamped only by that one parent flip.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}|null> */
    private const DOCUMENTS = [
        'invoices' => ['invoice_lines', 'invoice_id'],
        'bills' => ['bill_lines', 'bill_id'],
        'credit_memos' => ['credit_memo_lines', 'credit_memo_id'],
        'vendor_credits' => ['vendor_credit_lines', 'vendor_credit_id'],
        'cheques' => ['cheque_lines', 'cheque_id'],
        'deposits' => ['deposit_lines', 'deposit_id'],
        'customer_receipts' => ['receipt_applications', 'customer_receipt_id'],
        'bill_payments' => ['bill_payment_applications', 'bill_payment_id'],
        'sales_receipts' => ['sales_receipt_lines', 'sales_receipt_id'],
        'expenses' => ['expense_lines', 'expense_id'],
        'transfers' => null,
        'stock_adjustments' => ['stock_adjustment_lines', 'stock_adjustment_id'],
        'tax_return_payments' => null,
    ];

    public function up(): void
    {
        if (! PostedGuardTriggers::supported()) {
            return;
        }

        PostedGuardTriggers::journal();

        foreach (self::DOCUMENTS as $header => $child) {
            PostedGuardTriggers::document($header);
            if ($child !== null) {
                PostedGuardTriggers::child($header, $child[0], $child[1]);
            }
        }
    }

    public function down(): void
    {
        if (! PostedGuardTriggers::supported()) {
            return;
        }

        foreach (PostedGuardTriggers::journalTriggerNames() as $name) {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$name);
        }

        foreach (self::DOCUMENTS as $header => $child) {
            PostedGuardTriggers::dropDocument($header);
            if ($child !== null) {
                PostedGuardTriggers::dropChild($child[0]);
            }
        }
    }
};
