<?php

namespace App\Services\Tax;

use App\Enums\BillStatus;
use App\Enums\CreditMemoStatus;
use App\Enums\InvoiceStatus;
use App\Enums\VendorCreditStatus;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Services\Reporting\ReportCalculator;
use App\Support\Currency;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Saudi VAT return figures from posted sales and purchase documents.
 * Zero-rated and exempt supplies have no payable-account line, so the
 * document lines are the source rather than the tax ledger alone.
 */
class SaudiVatReturnCalculator
{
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
        $sales = $this->emptyBuckets();
        $purchases = $this->emptyBuckets();

        $this->accumulateDocuments(
            Invoice::query()
                ->where('company_id', $company->id)
                ->whereIn('status', [InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid])
                ->whereDate('invoice_date', '>=', $start->toDateString())
                ->whereDate('invoice_date', '<=', $end->toDateString())
                ->with('lines.taxCode')
                ->get(),
            'invoice_date',
            1,
            $sales,
        );

        $this->accumulateDocuments(
            CreditMemo::query()
                ->where('company_id', $company->id)
                ->where('status', CreditMemoStatus::Posted)
                ->whereDate('credit_memo_date', '>=', $start->toDateString())
                ->whereDate('credit_memo_date', '<=', $end->toDateString())
                ->with('lines.taxCode')
                ->get(),
            'credit_memo_date',
            -1,
            $sales,
        );

        $this->accumulateDocuments(
            Bill::query()
                ->where('company_id', $company->id)
                ->whereIn('status', [BillStatus::Posted, BillStatus::Partial, BillStatus::Paid])
                ->whereDate('bill_date', '>=', $start->toDateString())
                ->whereDate('bill_date', '<=', $end->toDateString())
                ->with('lines.taxCode')
                ->get(),
            'bill_date',
            1,
            $purchases,
        );

        $this->accumulateDocuments(
            VendorCredit::query()
                ->where('company_id', $company->id)
                ->where('status', VendorCreditStatus::Posted)
                ->whereDate('vendor_credit_date', '>=', $start->toDateString())
                ->whereDate('vendor_credit_date', '<=', $end->toDateString())
                ->with('lines.taxCode')
                ->get(),
            'vendor_credit_date',
            -1,
            $purchases,
        );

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
     * @param  Collection<int, Invoice|CreditMemo|Bill|VendorCredit>  $documents
     * @param  array{standard: int, standard_vat: int, zero: int, exempt: int}  $buckets
     */
    private function accumulateDocuments(Collection $documents, string $dateField, int $sign, array &$buckets): void
    {
        foreach ($documents as $document) {
            $rate = (string) ($document->fx_rate ?: '1');

            foreach ($document->lines as $line) {
                $bucket = $this->bucket($line->taxCode, (int) $line->line_tax_cents);
                $base = Currency::toHomeCents((int) $line->line_subtotal_cents, $rate);
                $tax = Currency::toHomeCents((int) $line->line_tax_cents + (int) ($line->secondary_tax_cents ?? 0), $rate);

                if ($bucket === 'standard') {
                    $buckets['standard'] += $sign * $base;
                    $buckets['standard_vat'] += $sign * $tax;
                } elseif ($bucket === 'zero') {
                    $buckets['zero'] += $sign * $base;
                } elseif ($bucket === 'exempt') {
                    $buckets['exempt'] += $sign * $base;
                }
            }
        }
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
