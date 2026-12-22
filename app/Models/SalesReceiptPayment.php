<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tender on a sales receipt. amount_cents is what the tender settles;
 * tendered_cents is what the customer handed over (cash only), and the
 * difference is the change recorded on the receipt.
 */
#[Fillable([
    'sales_receipt_id', 'payment_method_id', 'account_id', 'kind',
    'amount_cents', 'tendered_cents', 'reference', 'line_order',
])]
class SalesReceiptPayment extends Model
{
    public function salesReceipt(): BelongsTo
    {
        return $this->belongsTo(SalesReceipt::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'tendered_cents' => 'integer',
        ];
    }
}
