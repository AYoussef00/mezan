<?php

namespace App\Actions\Purchasing;

use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PaymentTerm;
use App\Models\PurchaseOrder;
use App\Models\TaxCode;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\PostingGuard;
use App\Services\Posting\TaxCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Builds or updates a bill header and its line items, recalculating totals.
 * Shared by the Livewire forms (vendor bill + employee reimbursement) and the
 * API. Does NOT post — the caller decides whether to hand the result to
 * BillPoster.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   bill_type:        ?string  'vendor'|'reimbursement' (default vendor)
 *   bill_no:          ?string  (null → auto-generated, BILL/REIM prefix by type)
 *   vendor_reference: ?string
 *   bill_date:        string
 *   due_date:         ?string  (null → derived from terms, else bill_date)
 *   terms_id:         ?int
 *   memo:             ?string
 *   lines: array<int, array{
 *     item_id: ?int, warehouse_id?: ?int, purchase_order_line_id?: ?int, account_id: int, description: ?string,
 *     quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     tax_override_cents: ?int, class_id: ?int, location_id: ?int
 *   }>
 *
 * tax_override_cents, when non-null, is the exact tax the user typed and wins
 * over the tax code's computed amount.
 */
final class SaveBill
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Bill $bill = null): Bill
    {
        return DB::transaction(function () use ($data, $bill): Bill {
            if ($bill?->exists) {
                PostingGuard::lockDraft($bill);
            }

            $company = app('current_company');
            if ($bill?->exists && (int) $bill->company_id !== (int) $company->id) {
                abort(404);
            }
            $billType = isset($data['bill_type'])
                ? BillType::from($data['bill_type'])
                : ($bill?->bill_type ?? BillType::Vendor);

            $orderId = $bill?->exists ? $bill->purchase_order_id : ($data['purchase_order_id'] ?? null);
            $order = $orderId ? PurchaseOrder::where('company_id', $company->id)
                ->where('contact_id', $data['contact_id'])->where('status', '!=', PurchaseOrderStatus::Cancelled)
                ->lockForUpdate()->find($orderId) : null;
            if ($orderId && (! $order || $billType !== BillType::Vendor)) {
                throw ValidationException::withMessages(['contact_id' => __('purchase_stock.invalid_order')]);
            }

            $billDate = CarbonImmutable::parse($data['bill_date']);
            $dueDate = $this->resolveDueDate($data, $billDate);

            $header = [
                'contact_id' => $data['contact_id'],
                'vendor_reference' => $data['vendor_reference'] ?? null,
                'bill_date' => $billDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'terms_id' => $data['terms_id'] ?? null,
                'memo' => $data['memo'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // bill too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['bill_no'] ?? null)) {
                $header['bill_no'] = $data['bill_no'];
            }

            if ($bill && $bill->exists) {
                $bill->update($header);
            } else {
                $prefix = $billType === BillType::Reimbursement ? 'REIM' : 'BILL';

                $bill = Bill::create($header + [
                    'bill_type' => $billType,
                    'bill_no' => $data['bill_no']
                        ?? $this->numbers->next($company, Bill::class, 'bill_no', $prefix),
                    // Set only at creation so a later edit can't wipe the link to the
                    // purchase order this bill receives against.
                    'purchase_order_id' => $data['purchase_order_id'] ?? null,
                    'status' => BillStatus::Draft,
                    'currency_code' => $this->resolveCurrencyCode($company, $data),
                ]);
            }

            $previous = $bill->lines()->get()->values();
            $bill->lines()->delete();
            $sources = $order?->lines()->with('billLines.bill')->get()->keyBy('id');
            $requested = [];

            foreach (array_values($data['lines']) as $index => $line) {
                // Older clients omit both fields when editing a draft. Preserve
                // the original association for an unchanged item in that slot.
                $old = $previous->get($index);
                $sameItem = $old && (int) $old->item_id === (int) ($line['item_id'] ?? null);
                $sourceId = $line['purchase_order_line_id'] ?? ($sameItem ? $old->purchase_order_line_id : null);
                $source = $sources?->get($sourceId);
                $warehouseId = $line['warehouse_id'] ?? $source?->warehouse_id ?? ($sameItem ? $old->warehouse_id : null);
                if ($sourceId || ($order && ! empty($line['item_id']))) {
                    if (! $source || (int) $source->item_id !== (int) ($line['item_id'] ?? null)
                        || ($source->warehouse_id && (int) $source->warehouse_id !== (int) $warehouseId)) {
                        throw ValidationException::withMessages(["lines.$index.purchase_order_line_id" => __('purchase_stock.invalid_order')]);
                    }
                    $qty = (int) round($line['quantity'] * 10000);
                    $requested[$sourceId] = ($requested[$sourceId] ?? 0) + $qty;
                    if ($qty <= 0 || $requested[$sourceId] > round($source->qtyBackordered() * 10000)) {
                        throw ValidationException::withMessages(["lines.$index.quantity" => __('Cannot bill more than the outstanding quantity for a line.')]);
                    }
                }

                $taxCode = isset($line['tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->find($line['tax_code_id'])
                    : null;

                $secondaryTaxCode = isset($line['secondary_tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->find($line['secondary_tax_code_id'])
                    : null;

                $totals = $this->taxCalculator->line(
                    (string) $line['quantity'],
                    (int) $line['unit_price_cents'],
                    $taxCode,
                    (int) ($line['line_discount_cents'] ?? 0),
                    $line['line_discount_pct'] ?? null,
                    0,
                    null,
                    $secondaryTaxCode,
                );

                // A tax amount only means something against a tax code: with no
                // code there is no agency to post it to, so the poster would skip
                // it and the rounding plug would quietly push it into an expense.
                $override = $taxCode !== null && isset($line['tax_override_cents']) ? (int) $line['tax_override_cents'] : null;
                $taxCents = $override !== null ? (int) $override : $totals['tax_cents'];

                $secondaryOverride = $secondaryTaxCode !== null && isset($line['secondary_tax_override_cents']) ? (int) $line['secondary_tax_override_cents'] : null;
                $secondaryTaxCents = $secondaryOverride !== null ? (int) $secondaryOverride : $totals['secondary_tax_cents'];

                $bill->lines()->create([
                    'item_id' => $line['item_id'] ?? null,
                    'warehouse_id' => PurchaseStock::draftWarehouse($company->id, $line['item_id'] ?? null, $warehouseId, 'receive'),
                    'purchase_order_line_id' => $sourceId,
                    'account_id' => $line['account_id'],
                    'description' => $line['description'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit_price_cents' => (int) $line['unit_price_cents'],
                    'line_discount_cents' => $totals['discount_cents'],
                    'line_discount_pct' => $line['line_discount_pct'] ?? null,
                    'tax_code_id' => $taxCode?->id,
                    'secondary_tax_code_id' => $secondaryTaxCode?->id,
                    'line_subtotal_cents' => $totals['subtotal_cents'],
                    'line_tax_cents' => $taxCents,
                    'tax_override_cents' => $override !== null ? (int) $override : null,
                    'secondary_tax_cents' => $secondaryTaxCents,
                    'secondary_tax_override_cents' => $secondaryOverride !== null ? (int) $secondaryOverride : null,
                    'line_total_cents' => $totals['subtotal_cents'] + $taxCents + $secondaryTaxCents,
                    'line_order' => $index,
                    'class_id' => $line['class_id'] ?? null,
                    'location_id' => $line['location_id'] ?? null,
                ]);
            }

            $bill->refresh();
            $bill->recalculateTotals();

            return $bill;
        });
    }

    /**
     * The bill's currency: an explicit override, else the vendor's currency.
     * Null for the home currency.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCurrencyCode(Company $company, array $data): ?string
    {
        $code = $data['currency_code'] ?? Contact::find($data['contact_id'])?->currency_code;

        if ($code === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper($code);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function resolveDueDate(array $data, CarbonImmutable $billDate): CarbonImmutable
    {
        if (! empty($data['due_date'])) {
            return CarbonImmutable::parse($data['due_date']);
        }

        if (! empty($data['terms_id'])) {
            $term = PaymentTerm::find($data['terms_id']);
            if ($term) {
                return $term->dueDateFrom($billDate);
            }
        }

        return $billDate;
    }
}
