<?php

namespace App\Actions\Sales;

use App\Enums\CreditMemoStatus;
use App\Enums\InvoiceStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\CreditMemo;
use App\Models\CreditMemoLine;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\StockMovement;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Support\Facades\DB;

final class CreditMemoReturns
{
    /** Serialize returns and invoice voids on the original invoice, including partial returns. */
    public static function source(CreditMemo $memo): ?Invoice
    {
        if (! $memo->source_invoice_id) {
            return null;
        }

        $invoice = Invoice::query()->where('company_id', $memo->company_id)
            ->where('contact_id', $memo->contact_id)
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Void->value])
            ->lockForUpdate()->find($memo->source_invoice_id);
        if (! $invoice) {
            throw new PostingValidationException(__('sales_stock.invalid_source'));
        }

        return $invoice;
    }

    /** @return array{source_invoice_line_id: ?int, return_to_stock: bool, warehouse_id: ?int} */
    public static function fields(?Invoice $invoice, array $line): array
    {
        $sourceId = $line['source_invoice_line_id'] ?? null;
        $itemId = $line['item_id'] ?? null;
        $source = $sourceId ? $invoice?->lines->find($sourceId) : null;
        if ($sourceId && (! $source || (int) $source->item_id !== (int) $itemId)) {
            throw new PostingValidationException(__('sales_stock.invalid_source'));
        }

        $tracked = $itemId && Item::query()->whereKey($itemId)->where('track_inventory', true)->exists();
        $physical = (bool) ($line['return_to_stock'] ?? ($invoice && $tracked && (float) $line['quantity'] > 0));
        $warehouseId = null;
        if ($physical) {
            // Header-only clients can omit the source line only for an unambiguous sale.
            if (! $source && $invoice) {
                $matches = $invoice->lines->where('item_id', $itemId);
                $source = $matches->count() === 1 ? $matches->first() : null;
            }
            if (! $tracked || ! $source || (float) $line['quantity'] <= 0) {
                throw new PostingValidationException(__('sales_stock.invalid_source'));
            }
            $warehouseId = WarehouseAccess::resolve(
                $invoice->company_id, $line['warehouse_id'] ?? $source->warehouse_id, 'receive'
            )->id;
        }

        return ['source_invoice_line_id' => $source?->id, 'return_to_stock' => $physical, 'warehouse_id' => $warehouseId];
    }

    /** Exact remaining cents, including earlier lines in this same posting and excluding voids. */
    public static function cost(CreditMemo $memo, CreditMemoLine $line, ?Invoice $invoice): int
    {
        if (! $invoice || ! $line->source_invoice_line_id || ! $line->item?->track_inventory
            || bccomp($line->quantity, '0', 4) <= 0) {
            throw new PostingValidationException(__('sales_stock.invalid_source'));
        }

        $issue = StockMovement::query()->where('company_id', $memo->company_id)
            ->where('source_type', Invoice::class)->where('source_id', $invoice->id)
            ->where('source_line_id', $line->source_invoice_line_id)->where('item_id', $line->item_id)
            ->whereNull('reversal_of_movement_id')->where('qty_change', '<', 0)->lockForUpdate()->first();
        if (! $issue) {
            throw new PostingValidationException(__('sales_stock.invalid_source'));
        }

        $remainingQty = bcsub('0', $issue->qty_change, 4);
        $remainingCost = -(int) $issue->total_cost_cents;
        $returns = DB::table('stock_movements as m')
            ->join('credit_memo_lines as l', 'l.id', '=', 'm.source_line_id')
            ->join('credit_memos as c', 'c.id', '=', 'l.credit_memo_id')
            ->where('m.company_id', $memo->company_id)->where('m.source_type', CreditMemo::class)
            ->whereColumn('m.source_id', 'c.id')->whereNull('m.reversal_of_movement_id')
            ->where('l.source_invoice_line_id', $line->source_invoice_line_id)
            ->where(fn ($query) => $query->where('c.status', CreditMemoStatus::Posted->value)->orWhere('c.id', $memo->id))
            ->lockForUpdate()->get(['m.qty_change', 'm.total_cost_cents']);
        foreach ($returns as $return) {
            $remainingQty = bcsub($remainingQty, $return->qty_change, 4);
            $remainingCost -= (int) $return->total_cost_cents;
        }

        if (bccomp($line->quantity, $remainingQty, 4) > 0 || $remainingCost < 0) {
            throw new PostingValidationException(__('sales_stock.too_many_returns'));
        }

        // Allocate a share of the unreturned value; the final return takes every residual cent.
        $share = bcdiv(bcmul((string) $remainingCost, $line->quantity, 4), $remainingQty, 1);

        return (int) bcadd($share, '0.5', 0);
    }
}
