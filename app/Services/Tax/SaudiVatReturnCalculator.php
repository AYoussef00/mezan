<?php

namespace App\Services\Tax;

use App\Enums\BillStatus;
use App\Enums\ChequeStatus;
use App\Enums\CreditMemoStatus;
use App\Enums\ExpenseStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SalesReceiptStatus;
use App\Enums\VendorCreditStatus;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\SalesReceipt;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Services\Reporting\ReportCalculator;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Saudi VAT return figures from posted sales and purchase documents.
 * Zero-rated and exempt supplies have no payable-account line, so the
 * document lines are the source rather than the tax ledger alone.
 */
class SaudiVatReturnCalculator
{
    // Source date, live statuses, void status, direction.
    private const SALES = [
        Invoice::class => ['invoice_date', [InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid], InvoiceStatus::Void, 1],
        SalesReceipt::class => ['receipt_date', [SalesReceiptStatus::Posted], SalesReceiptStatus::Void, 1],
        CreditMemo::class => ['credit_memo_date', [CreditMemoStatus::Posted], CreditMemoStatus::Void, -1],
    ];

    private const PURCHASES = [
        Bill::class => ['bill_date', [BillStatus::Posted, BillStatus::Partial, BillStatus::Paid], BillStatus::Void, 1],
        Expense::class => ['expense_date', [ExpenseStatus::Posted], ExpenseStatus::Void, 1],
        Cheque::class => ['cheque_date', [ChequeStatus::Posted], ChequeStatus::Void, 1],
        VendorCredit::class => ['vendor_credit_date', [VendorCreditStatus::Posted], VendorCreditStatus::Void, -1],
    ];

    public function __construct(protected ReportCalculator $reports) {}

    /**
     * @return array{
     *     standard_sales_cents: int,
     *     standard_sales_vat_cents: int,
     *     zero_rated_sales_cents: int,
     *     exempt_sales_cents: int,
     *     standard_purchases_cents: int,
     *     input_vat_cents: int,
     *     net_vat_cents: int,
     *     vat_payable_balance_cents: int,
     *     difference_cents: int
     * }
     */
    public function forPeriod(Company $company, CarbonInterface $start, CarbonInterface $end): array
    {
        $from = $start->toDateString();
        $until = CarbonImmutable::instance($end)->addDay()->toDateString();
        $sales = $this->totals($company, $from, $until, purchases: false);
        $purchases = $this->totals($company, $from, $until, purchases: true);

        $net = $sales['standard_vat'] - $purchases['standard_vat'];
        $agency = TaxAgency::query()->where('company_id', $company->id)->orderBy('id')->first();
        $movement = 0;
        if ($agency) {
            $movement = $this->reports->salesTaxClosingBalance($agency, $end)
                - $this->reports->salesTaxOpeningBalance($agency, $start);
        }

        return [
            'standard_sales_cents' => $sales['standard'],
            'standard_sales_vat_cents' => $sales['standard_vat'],
            'zero_rated_sales_cents' => $sales['zero'],
            'exempt_sales_cents' => $sales['exempt'],
            'standard_purchases_cents' => $purchases['standard'],
            'input_vat_cents' => $purchases['standard_vat'],
            'net_vat_cents' => $net,
            'vat_payable_balance_cents' => $movement,
            'difference_cents' => $movement - $net,
        ];
    }

    /**
     * @return array{standard: int, standard_vat: int, zero: int, exempt: int}
     */
    private function emptyBuckets(): array
    {
        return ['standard' => 0, 'standard_vat' => 0, 'zero' => 0, 'exempt' => 0];
    }

    /**
     * @return array{standard: int, standard_vat: int, zero: int, exempt: int}
     */
    private function totals(Company $company, string $from, string $until, bool $purchases): array
    {
        $totals = $this->emptyBuckets();
        $sources = $purchases ? self::PURCHASES : self::SALES;

        foreach ($sources as $model => [$date, $statuses, $void, $sign]) {
            $documents = $model::query()
                ->where('company_id', $company->id)
                ->with(['lines.taxCode', 'lines.secondaryTaxCode']);

            if ($model !== SalesReceipt::class && $model !== Expense::class) {
                $documents->where(fn (Builder $q) => $q->whereNull('is_opening_balance')->orWhere('is_opening_balance', false));
            }

            // A later void leaves the original in its source period. Only a
            // posted reversal offsets it, on the reversal's own journal date.
            $originals = (clone $documents)
                ->where($date, '>=', $from)->where($date, '<', $until)
                ->where(fn (Builder $q) => $q->whereIn('status', $statuses)
                    ->orWhere(fn (Builder $q) => $q->where('status', $void)
                        ->whereHas('journalEntry.reversedBy', fn (Builder $entry) => $entry->where('is_posted', true))));
            $reversals = $documents->where('status', $void)
                ->whereHas('journalEntry.reversedBy', fn (Builder $entry) => $entry
                    ->where('is_posted', true)
                    ->where('entry_date', '>=', $from)->where('entry_date', '<', $until));

            foreach ([$sign => $originals, -$sign => $reversals] as $direction => $query) {
                foreach ($query->lazyById(200) as $document) {
                    $amounts = $this->documentAmounts($document, $purchases);
                    $rate = (string) ($document->fx_rate ?: '1');
                    $documentSign = $document instanceof SalesReceipt ? $document->sign() : 1;

                    // Like posting, convert the accumulated VAT once per
                    // document, not once per line with a separate rounding.
                    foreach ($amounts as $key => $cents) {
                        $totals[$key] += $direction * $documentSign * Currency::toHomeCents($cents, $rate);
                    }
                }
            }
        }

        return $totals;
    }

    /**
     * @return array{standard: int, standard_vat: int, zero: int, exempt: int}
     */
    private function documentAmounts(
        Invoice|SalesReceipt|CreditMemo|Bill|Expense|Cheque|VendorCredit $document,
        bool $purchases,
    ): array {
        $amounts = $this->emptyBuckets();
        $payNow = $document instanceof Expense || $document instanceof Cheque;

        foreach ($document->lines as $line) {
            $bucket = null;
            $taxes = [
                [$line->taxCode, (int) ($payNow ? $line->tax_cents : $line->line_tax_cents)],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ];

            // Count the base once, but respect each tax's own recoverability.
            foreach ($taxes as [$code, $tax]) {
                $category = $this->bucket($code, $tax);
                if ($category === 'standard') {
                    $bucket = 'standard';
                    if (! $purchases || $code?->is_recoverable) {
                        $amounts['standard_vat'] += $tax;
                    }
                } else {
                    $bucket ??= $category;
                }
            }

            if ($bucket !== null) {
                $amounts[$bucket] += (int) ($payNow ? $line->amount_cents : $line->line_subtotal_cents);
            }
        }

        return $amounts;
    }

    private function bucket(?TaxCode $code, int $taxCents): ?string
    {
        $taxCode = strtoupper((string) ($code?->code ?? ''));

        if ($taxCode === 'EX' || ($code !== null && ! $code->is_recoverable && $code->ratePercent() <= 0 && $taxCode !== 'ZR')) {
            return 'exempt';
        }

        if ($taxCode === 'ZR' || ($code !== null && $code->ratePercent() <= 0 && $taxCents === 0)) {
            return 'zero';
        }

        if (($code !== null && $code->ratePercent() > 0) || $taxCents > 0) {
            return 'standard';
        }

        return null;
    }
}
