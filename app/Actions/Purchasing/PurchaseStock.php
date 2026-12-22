<?php

namespace App\Actions\Purchasing;

use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\VendorCreditStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\VendorCredit;
use App\Models\VendorCreditLine;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Validation\ValidationException;

final class PurchaseStock
{
    public static function guardCompany(Bill|VendorCredit $document): void
    {
        if (app()->bound('current_company') && (int) $document->company_id !== (int) app('current_company')->id) {
            abort(404);
        }
    }

    public static function preparePosting(Bill|VendorCredit $document): void
    {
        self::guardCompany($document);
        foreach ($document->lines as $line) {
            if ($line->item_id && (int) $line->item?->company_id !== (int) $document->company_id) {
                throw new PostingValidationException(__('purchase_stock.invalid_item'));
            }
            if (! $line->item?->track_inventory || ($line instanceof VendorCreditLine && ! $line->returns_stock)) {
                continue;
            }
            if ((float) $line->quantity <= 0) {
                throw new PostingValidationException(__('purchase_stock.positive_quantity'));
            }

            $warehouse = WarehouseAccess::resolve(
                $document->company_id, $line->warehouse_id, $document instanceof Bill ? 'receive' : 'issue',
            );
            // Pin the actual warehouse on pre-migration and imported drafts too.
            if ($line->warehouse_id === null) {
                $line->update(['warehouse_id' => $warehouse->id]);
            }
        }
    }

    public static function draftWarehouse(int $companyId, ?int $itemId, ?int $warehouseId, string $ability): ?int
    {
        if ($itemId === null) {
            return null;
        }

        $item = Item::where('company_id', $companyId)->findOrFail($itemId);
        if (! $item->track_inventory) {
            return null;
        }

        return WarehouseAccess::resolve($companyId, $warehouseId, $ability)->id;
    }

    /**
     * Drafts don't reserve stock or consume return allowances. Recheck under
     * the source bill lock at posting (also taken by BillPoster::void).
     */
    public static function validateReturns(VendorCredit $credit, bool $posting): void
    {
        $groups = $credit->lines->whereNotNull('source_bill_line_id')->groupBy('source_bill_line_id')->sortKeys();
        foreach ($groups as $sourceId => $lines) {
            $source = BillLine::whereHas('bill', fn ($q) => $q->where('company_id', $credit->company_id))
                ->find($sourceId);
            $bill = $source?->bill()->where('company_id', $credit->company_id)
                ->where('contact_id', $credit->contact_id)->where('bill_type', BillType::Vendor)
                ->whereIn('status', [BillStatus::Posted, BillStatus::Partial, BillStatus::Paid])
                ->when($posting, fn ($q) => $q->lockForUpdate())->first();

            if (! $bill || $lines->contains(fn ($line) => $line->item_id !== $source->item_id)) {
                self::invalidReturn($lines->first(), 'invalid_source', $posting);
            }

            $physical = $lines->filter(fn ($line) => $line->isStockReturn());
            if ($physical->isEmpty()) {
                continue;
            }

            $receipt = StockMovement::where('company_id', $credit->company_id)
                ->where('source_type', Bill::class)->where('source_id', $bill->id)
                ->where('source_line_id', $sourceId)->where('item_id', $source->item_id)
                ->whereNull('reversal_of_movement_id')->where('qty_change', '>', 0)->first();
            if (! $receipt || $physical->contains(fn ($line) => (int) $line->warehouse_id !== (int) $receipt->warehouse_id)) {
                self::invalidReturn($physical->first(), 'invalid_source', $posting);
            }

            // A locking read sees a concurrently committed return even under
            // repeatable-read. Sum all rows in this credit for the same source.
            $returned = self::postedReturns($credit->company_id)
                ->where('source_bill_line_id', $sourceId)
                ->when($posting, fn ($q) => $q->lockForUpdate())
                ->pluck('vendor_credit_lines.quantity')->sum();
            if (round(($returned + $physical->sum('quantity')) * 10000) > round($receipt->qty_change * 10000)) {
                self::invalidReturn($physical->first(), 'excess_return', $posting);
            }
        }
    }

    public static function guardBillVoid(Bill $bill): void
    {
        if (self::postedReturns($bill->company_id)
            ->whereIn('source_bill_line_id', $bill->lines()->select('id'))
            ->lockForUpdate()->first(['vendor_credit_lines.id'])) {
            throw new PostingValidationException(__('purchase_stock.void_returns_first'));
        }
    }

    private static function postedReturns(int $companyId): \Illuminate\Database\Eloquent\Builder
    {
        return VendorCreditLine::query()
            ->join('vendor_credits', 'vendor_credits.id', '=', 'vendor_credit_lines.vendor_credit_id')
            ->where('vendor_credits.company_id', $companyId)
            ->where('vendor_credits.status', VendorCreditStatus::Posted)
            ->where('vendor_credit_lines.returns_stock', true);
    }

    private static function invalidReturn(VendorCreditLine $line, string $key, bool $posting): never
    {
        $message = __('purchase_stock.'.$key);
        if ($posting) {
            throw new PostingValidationException($message);
        }

        throw ValidationException::withMessages(["lines.{$line->line_order}.source_bill_line_id" => $message]);
    }
}
