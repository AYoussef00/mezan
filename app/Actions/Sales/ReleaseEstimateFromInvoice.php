<?php

namespace App\Actions\Sales;

use App\Enums\EstimateStatus;
use App\Models\Estimate;
use App\Models\Invoice;

/**
 * Clears the estimate → invoice conversion link when the invoice is voided or
 * deleted, so the estimate can be converted again. Keeps Converted status when
 * the estimate still points at a live sales order.
 */
final class ReleaseEstimateFromInvoice
{
    public function handle(Invoice $invoice): void
    {
        Estimate::query()
            ->where('converted_invoice_id', $invoice->id)
            ->get()
            ->each(function (Estimate $estimate): void {
                $stillConvertedViaSalesOrder = $estimate->converted_sales_order_id !== null;

                $estimate->forceFill([
                    'converted_invoice_id' => null,
                    'status' => $stillConvertedViaSalesOrder
                        ? EstimateStatus::Converted
                        : EstimateStatus::Accepted,
                ])->save();
            });
    }
}
