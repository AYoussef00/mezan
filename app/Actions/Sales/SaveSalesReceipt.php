<?php

namespace App\Actions\Sales;

use App\Enums\SalesReceiptStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\PostingGuard;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\TaxCalculator;
use App\Support\Tax\InclusiveTaxSplit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a sales-receipt header and its line items, recalculating
 * totals. Shared by the Livewire form and the API. Does NOT post — the caller
 * decides whether to hand the result to {@see SalesReceiptPoster}.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:            ?int   (optional — a walk-in cash sale needs no customer)
 *   sales_receipt_no:      ?string (null → auto-generated SR-000001)
 *   receipt_date:          string
 *   deposit_to_account_id: int     (Undeposited Funds or a bank account)
 *   payment_method_id:     ?int
 *   reference:             ?string (cheque #, auth code, …)
 *   memo:                 ?string
 *   currency_code:        ?string
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int, line_discount_cents: ?int,
 *     line_discount_pct: ?string, tax_code_id: ?int, class_id: ?int, location_id: ?int,
 *     fund_id: ?int
 *   }>
 */
final class SaveSalesReceipt
{
    /** Header fields a point-of-sale sync may set; the form never sends them. */
    private const POS_FIELDS = [
        'kind', 'refund_of_sales_receipt_id', 'pos_register_id', 'pos_session_id',
        'client_uuid', 'device_sequence', 'issued_at', 'change_cents', 'uuid', 'zatca_qr', 'pos_sync_error',
    ];

    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?SalesReceipt $receipt = null): SalesReceipt
    {
        return DB::transaction(function () use ($data, $receipt): SalesReceipt {
            if ($receipt?->exists) {
                PostingGuard::lockDraft($receipt);
            }

            $company = app('current_company');
            $receiptDate = CarbonImmutable::parse($data['receipt_date']);

            $inclusive = (bool) ($data['prices_include_tax'] ?? false);
            $header = [
                'contact_id' => $data['contact_id'] ?? null,
                'receipt_date' => $receiptDate->toDateString(),
                'deposit_to_account_id' => $data['deposit_to_account_id'],
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'memo' => $data['memo'] ?? null,
                'prices_include_tax' => $inclusive,
            ] + array_intersect_key($data, array_flip(self::POS_FIELDS));

            // The number is user-editable, so a correction has to reach an existing
            // sales receipt too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['sales_receipt_no'] ?? null)) {
                $header['sales_receipt_no'] = $data['sales_receipt_no'];
            }

            if ($receipt && $receipt->exists) {
                $receipt->update($header);
            } else {
                $receipt = SalesReceipt::create($header + [
                    'sales_receipt_no' => $data['sales_receipt_no']
                        ?? $this->numbers->next($company, SalesReceipt::class, 'sales_receipt_no', 'SR'),
                    'status' => SalesReceiptStatus::Draft,
                    'currency_code' => $this->resolveCurrencyCode($company, $data),
                ]);
            }

            $receipt->lines()->delete();

            foreach (array_values($data['lines']) as $index => $line) {
                $taxCode = isset($line['tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->find($line['tax_code_id'])
                    : null;

                $secondaryTaxCode = isset($line['secondary_tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->find($line['secondary_tax_code_id'])
                    : null;

                $totals = $inclusive
                    ? $this->inclusiveLine($line, $taxCode, $secondaryTaxCode)
                    : $this->taxCalculator->line(
                        (string) $line['quantity'],
                        (int) $line['unit_price_cents'],
                        $taxCode,
                        (int) ($line['line_discount_cents'] ?? 0),
                        $line['line_discount_pct'] ?? null,
                        0,
                        null,
                        $secondaryTaxCode,
                    );

                $receipt->lines()->create([
                    'source_line_id' => $line['source_line_id'] ?? null,
                    'description' => $line['description'] ?? null,
                    'service_date' => ! empty($line['service_date'])
                        ? CarbonImmutable::parse($line['service_date'])->toDateString()
                        : null,
                    'quantity' => $line['quantity'],
                    'unit_price_cents' => (int) $line['unit_price_cents'],
                    'line_discount_cents' => $totals['discount_cents'],
                    'line_discount_pct' => $line['line_discount_pct'] ?? null,
                    'account_id' => $line['account_id'],
                    'item_id' => $line['item_id'] ?? null,
                    'warehouse_id' => SalesLineWarehouse::resolve($company->id, $line, $receipt->isRefund() ? 'receive' : 'issue'),
                    'tax_code_id' => $taxCode?->id,
                    'secondary_tax_code_id' => $secondaryTaxCode?->id,
                    'line_subtotal_cents' => $totals['subtotal_cents'],
                    'line_tax_cents' => $totals['tax_cents'],
                    'secondary_tax_cents' => $totals['secondary_tax_cents'],
                    'line_total_cents' => $totals['total_cents'],
                    'line_order' => $index,
                    'class_id' => $line['class_id'] ?? null,
                    'location_id' => $line['location_id'] ?? null,
                    'fund_id' => $line['fund_id'] ?? null,
                ]);
            }

            if (array_key_exists('payments', $data)) {
                $receipt->payments()->delete();
                foreach (array_values($data['payments']) as $index => $payment) {
                    $receipt->payments()->create([
                        'payment_method_id' => $payment['payment_method_id'] ?? null,
                        'account_id' => $payment['account_id'],
                        'kind' => $payment['kind'],
                        'amount_cents' => (int) $payment['amount_cents'],
                        'tendered_cents' => isset($payment['tendered_cents']) ? (int) $payment['tendered_cents'] : null,
                        'reference' => $payment['reference'] ?? null,
                        'line_order' => $index,
                    ]);
                }
            }

            $receipt->refresh();
            $receipt->recalculateTotals();

            return $receipt;
        });
    }

    /**
     * A tax-inclusive line: the shelf price already contains VAT, so the
     * discounted gross is split into net and tax with the cents kept exact.
     *
     * @param  array<string, mixed>  $line
     * @return array{subtotal_cents: int, tax_cents: int, secondary_tax_cents: int, total_cents: int, discount_cents: int}
     */
    protected function inclusiveLine(array $line, ?TaxCode $taxCode, ?TaxCode $secondaryTaxCode): array
    {
        $gross = $this->taxCalculator->line(
            (string) $line['quantity'],
            (int) $line['unit_price_cents'],
            null,
            (int) ($line['line_discount_cents'] ?? 0),
            $line['line_discount_pct'] ?? null,
        );
        $split = InclusiveTaxSplit::split($gross['subtotal_cents'], $taxCode, $secondaryTaxCode);

        return [
            'subtotal_cents' => $split['net_cents'],
            'tax_cents' => $split['tax_cents'],
            'secondary_tax_cents' => $split['secondary_tax_cents'],
            'total_cents' => $gross['subtotal_cents'],
            'discount_cents' => $gross['discount_cents'],
        ];
    }

    /**
     * The document's currency: an explicit override, else the contact's currency.
     * Returns null for the home currency so single-currency receipts stay null.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCurrencyCode(Company $company, array $data): ?string
    {
        $code = $data['currency_code']
            ?? (isset($data['contact_id']) ? Contact::find($data['contact_id'])?->currency_code : null);

        if ($code === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper($code);
    }
}
