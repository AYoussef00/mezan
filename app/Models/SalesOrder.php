<?php

namespace App\Models;

use App\Actions\Sales\SalesOrderReservations;
use App\Concerns\BelongsToCompany;
use App\Enums\SalesOrderStatus;
use App\Exceptions\Posting\PostingValidationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'company_id', 'contact_id', 'sales_rep_id', 'order_no', 'order_date', 'expected_date',
    'terms_id', 'status', 'subtotal_cents', 'tax_cents', 'total_cents',
    'memo', 'customer_message', 'customer_po', 'ship_date', 'ship_via', 'fob', 'tracking_no',
])]
class SalesOrder extends Model
{
    use BelongsToCompany, SoftDeletes;

    // The API and Livewire both cancel by updating status directly. Keep the
    // status write and release atomic even when the caller has no transaction.
    public function save(array $options = [])
    {
        if (! $this->exists || ! $this->isDirty('status') || $this->status !== SalesOrderStatus::Cancelled) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options) {
            $order = SalesOrderReservations::lock($this->company_id, $this->id);
            if ($order->effectiveStatus() === SalesOrderStatus::Closed) {
                throw new PostingValidationException(__('sales_stock.invalid_order'));
            }
            if (! parent::save($options)) {
                return false;
            }
            SalesOrderReservations::releaseAll($order);
            $this->unsetRelation('lines');

            return true;
        });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function () {
            $order = SalesOrderReservations::lock($this->company_id, $this->id);
            if (in_array($order->effectiveStatus(), [SalesOrderStatus::Partial, SalesOrderStatus::Closed], true)) {
                throw new PostingValidationException(__('sales_stock.invalid_order'));
            }
            $deleted = parent::delete();
            if ($deleted) {
                SalesOrderReservations::releaseAll($order);
            }

            return $deleted;
        });
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<PaymentTerm, $this>
     */
    public function terms(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class, 'terms_id');
    }

    /**
     * The employee credited with the sale, if any.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'sales_rep_id');
    }

    /**
     * @return HasMany<SalesOrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class)->orderBy('line_order');
    }

    /**
     * Invoices generated from this order by fulfillment.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The status to display, deriving fulfillment from linked invoices so a
     * voided/deleted fulfillment invoice reverts the order without callbacks:
     * Cancelled is sticky; otherwise Closed when every line is fully invoiced,
     * Partial when some quantity is invoiced, else Open. Use this everywhere.
     */
    public function effectiveStatus(): SalesOrderStatus
    {
        if ($this->status === SalesOrderStatus::Cancelled) {
            return SalesOrderStatus::Cancelled;
        }

        $this->loadMissing('lines');

        if ($this->lines->isEmpty()) {
            return SalesOrderStatus::Open;
        }

        $anyInvoiced = false;
        $allFulfilled = true;

        foreach ($this->lines as $line) {
            if ($line->qtyInvoiced() > 0.00001) {
                $anyInvoiced = true;
            }
            if ($line->qtyBackordered() > 0.00001) {
                $allFulfilled = false;
            }
        }

        if ($allFulfilled) {
            return SalesOrderStatus::Closed;
        }

        return $anyInvoiced ? SalesOrderStatus::Partial : SalesOrderStatus::Open;
    }

    /**
     * Recalculate totals from line items and persist.
     */
    public function recalculateTotals(): void
    {
        $this->loadMissing('lines');

        $subtotal = (int) $this->lines->sum('line_subtotal_cents');
        $tax = (int) $this->lines->sum('line_tax_cents') + (int) $this->lines->sum('secondary_tax_cents');

        $this->forceFill([
            'subtotal_cents' => $subtotal,
            'tax_cents' => $tax,
            'total_cents' => $subtotal + $tax,
        ])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'expected_date' => 'date:Y-m-d',
            'ship_date' => 'date:Y-m-d',
            'status' => SalesOrderStatus::class,
            'subtotal_cents' => 'integer',
            'tax_cents' => 'integer',
            'total_cents' => 'integer',
        ];
    }
}
