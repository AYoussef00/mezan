<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaDocumentType;
use App\Models\Invoice;

/**
 * @deprecated Prefer {@see UblInvoiceBuilder}. Kept as a thin wrapper for older call sites/tests.
 */
final class SimplifiedUblBuilder
{
    public function __construct(
        private readonly UblInvoiceBuilder $builder = new UblInvoiceBuilder,
        private readonly InvoiceHashCalculator $hashes = new InvoiceHashCalculator,
    ) {}

    public function build(Invoice $invoice, ZatcaCompanySettings $settings, int $icv, string $previousHash): string
    {
        return $this->builder->build(
            $invoice,
            $settings,
            ZatcaDocumentType::Simplified,
            $icv,
            $previousHash,
        );
    }

    public function invoiceHash(string $xml): string
    {
        return $this->hashes->hash($xml);
    }
}
