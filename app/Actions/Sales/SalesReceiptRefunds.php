<?php

namespace App\Actions\Sales;

use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\SalesReceipt;
use App\Models\SalesReceiptLine;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Guards for a refund receipt: it must point at a posted sale, every line must
 * come from that sale, and the quantities refunded so far can never exceed
 * what was sold. Returned stock is valued at the cost the sale took out.
 */
final class SalesReceiptRefunds
{
    /** The original sale, locked so concurrent refunds against it serialize. */
    public static function original(SalesReceipt $refund): SalesReceipt
    {
        $original = SalesReceipt::query()
            ->where('company_id', $refund->company_id)
            ->where('kind', SalesReceipt::KIND_SALE)
            ->where('status', SalesReceiptStatus::Posted->value)
            ->with('lines')
            ->lockForUpdate()
            ->find($refund->refund_of_sales_receipt_id);

        if (! $original) {
            throw new PostingValidationException(__('pos.errors.refund_source'));
        }

        self::assertQuantities($refund, $original);

        return $original;
    }

    public static function hasLiveRefunds(SalesReceipt $sale): bool
    {
        return SalesReceipt::query()
            ->where('company_id', $sale->company_id)
            ->where('refund_of_sales_receipt_id', $sale->id)
            ->where('status', SalesReceiptStatus::Posted->value)
            ->exists();
    }

    /** Quantity of a sold line still open for refund, excluding $exceptRefundId. */
    public static function refundableQuantity(SalesReceiptLine $sold, ?int $exceptRefundId = null): string
    {
        $refunded = (string) DB::table('sales_receipt_lines as l')
            ->join('sales_receipts as r', 'r.id', '=', 'l.sales_receipt_id')
            ->where('l.source_line_id', $sold->id)
            ->where('r.status', SalesReceiptStatus::Posted->value)
            ->when($exceptRefundId, fn ($query) => $query->where('r.id', '<>', $exceptRefundId))
            ->sum('l.quantity');

        return bcsub((string) $sold->quantity, $refunded ?: '0', 4);
    }

    /** Exact remaining cost of the sold line; the last unit back takes every residual cent. */
    public static function cost(SalesReceipt $refund, SalesReceiptLine $line, SalesReceipt $original): int
    {
        $issue = StockMovement::query()
            ->where('company_id', $refund->company_id)
            ->where('source_type', SalesReceipt::class)->where('source_id', $original->id)
            ->where('source_line_id', $line->source_line_id)->where('item_id', $line->item_id)
            ->whereNull('reversal_of_movement_id')->where('qty_change', '<', 0)
            ->lockForUpdate()->first();
        if (! $issue) {
            throw new PostingValidationException(__('pos.errors.refund_source'));
        }

        $remainingQty = bcsub('0', (string) $issue->qty_change, 4);
        $remainingCost = -(int) $issue->total_cost_cents;
        $returns = DB::table('stock_movements as m')
            ->join('sales_receipt_lines as l', 'l.id', '=', 'm.source_line_id')
            ->join('sales_receipts as r', 'r.id', '=', 'l.sales_receipt_id')
            ->where('m.company_id', $refund->company_id)->where('m.source_type', SalesReceipt::class)
            ->whereColumn('m.source_id', 'r.id')->whereNull('m.reversal_of_movement_id')
            ->where('l.source_line_id', $line->source_line_id)
            ->where('m.qty_change', '>', 0)
            ->where(fn ($query) => $query->where('r.status', SalesReceiptStatus::Posted->value)->orWhere('r.id', $refund->id))
            ->lockForUpdate()->get(['m.qty_change', 'm.total_cost_cents']);
        foreach ($returns as $return) {
            $remainingQty = bcsub($remainingQty, (string) $return->qty_change, 4);
            $remainingCost -= (int) $return->total_cost_cents;
        }

        if (bccomp((string) $line->quantity, $remainingQty, 4) > 0 || $remainingCost < 0) {
            throw new PostingValidationException(__('pos.errors.refund_quantity'));
        }

        $share = bcdiv(bcmul((string) $remainingCost, (string) $line->quantity, 4), $remainingQty, 1);

        return (int) bcadd($share, '0.5', 0);
    }

    private static function assertQuantities(SalesReceipt $refund, SalesReceipt $original): void
    {
        $requested = [];
        foreach ($refund->lines as $line) {
            $sold = $original->lines->firstWhere('id', $line->source_line_id);
            if (! $sold || (int) $sold->item_id !== (int) $line->item_id || bccomp((string) $line->quantity, '0', 4) <= 0) {
                throw new PostingValidationException(__('pos.errors.refund_source'));
            }
            $requested[$sold->id] = bcadd($requested[$sold->id] ?? '0', (string) $line->quantity, 4);
        }

        foreach ($requested as $soldId => $quantity) {
            $sold = $original->lines->firstWhere('id', $soldId);
            if (bccomp($quantity, self::refundableQuantity($sold, $refund->id), 4) > 0) {
                throw new PostingValidationException(__('pos.errors.refund_quantity'));
            }
        }
    }
}
