<?php

namespace App\Actions\Sales;

use App\Enums\SalesOrderStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Inventory\WarehouseStock;

/** All callers hold a transaction. The order lock serializes edits, fulfillment and cancellation. */
final class SalesOrderReservations
{
    public static function lock(int $companyId, int $orderId): SalesOrder
    {
        return SalesOrder::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($orderId);
    }

    /** Backorders are allowed. Only reserve the part that is physically available. */
    public static function reserve(SalesOrderLine $line, string $quantity): void
    {
        if (! $line->item?->track_inventory || bccomp($quantity, '0', 4) <= 0) {
            return;
        }

        $balance = WarehouseStock::lock($line->item, $line->warehouse_id);
        $free = bcsub($balance->on_hand, $balance->reserved, 4);
        $qty = bccomp($quantity, $free, 4) > 0 ? $free : $quantity;
        if (bccomp($qty, '0', 4) > 0) {
            WarehouseStock::reserve($line->item, $line->warehouse_id, $qty);
            $line->forceFill(['reserved_quantity' => bcadd($line->reserved_quantity ?? '0', $qty, 4)])->save();
        }
    }

    public static function releaseAll(SalesOrder $order): void
    {
        foreach ($order->lines()->where('reserved_quantity', '>', 0)->with('item')->lockForUpdate()->get() as $line) {
            WarehouseAccess::resolve($order->company_id, $line->warehouse_id, 'issue');
            self::release($line, $line->reserved_quantity);
        }
    }

    public static function release(SalesOrderLine $line, string $quantity): void
    {
        $held = $line->reserved_quantity;
        if (bccomp($held, '0', 4) <= 0 || bccomp($quantity, '0', 4) <= 0) {
            return;
        }

        $qty = bccomp($quantity, $held, 4) > 0 ? $held : $quantity;
        WarehouseStock::release($line->item, $line->warehouse_id, $qty);
        $line->forceFill(['reserved_quantity' => bcsub($held, $qty, 4)])->save();
    }

    /** Never let an edited draft draw from a different order, item or warehouse. */
    public static function validateInvoice(Invoice $invoice): void
    {
        if (! $invoice->sales_order_id) {
            if ($invoice->lines->contains(fn (InvoiceLine $line) => $line->sales_order_line_id !== null)) {
                throw new PostingValidationException(__('sales_stock.invalid_order'));
            }

            return;
        }

        $order = self::lock($invoice->company_id, $invoice->sales_order_id);
        if ($order->status === SalesOrderStatus::Cancelled || (int) $order->contact_id !== (int) $invoice->contact_id) {
            throw new PostingValidationException(__('sales_stock.invalid_order'));
        }

        $sources = $order->lines()->lockForUpdate()->get()->keyBy('id');
        foreach ($invoice->lines as $line) {
            if (! $line->sales_order_line_id) {
                continue;
            }
            $source = $sources->get($line->sales_order_line_id);
            if (! $source || (int) $line->item_id !== (int) $source->item_id
                || ($source->warehouse_id && (int) $source->warehouse_id !== (int) $line->warehouse_id)
                || $source->qtyInvoiced() - $source->qtyOrdered() > 0.00001) {
                throw new PostingValidationException(__('sales_stock.invalid_order'));
            }
            $line->setRelation('salesOrderLine', $source);
        }
    }

    public static function restore(Invoice $invoice): void
    {
        if (! $invoice->sales_order_id) {
            return;
        }
        $order = SalesOrder::query()->lockForUpdate()->find($invoice->sales_order_id);
        if (! $order || $order->status === SalesOrderStatus::Cancelled) {
            return;
        }
        $sources = $order->lines()->lockForUpdate()->get()->keyBy('id');
        foreach ($invoice->lines as $line) {
            $source = $sources->get($line->sales_order_line_id);
            if ($source?->warehouse_id && (int) $source->warehouse_id === (int) $line->warehouse_id) {
                self::reserve($source, $line->quantity);
            }
        }
    }
}
