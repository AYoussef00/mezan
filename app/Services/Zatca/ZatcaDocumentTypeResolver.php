<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaDocumentType;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;

final class ZatcaDocumentTypeResolver
{
    public function resolve(Invoice $invoice): ZatcaDocumentType
    {
        return $this->isStandardBuyer($invoice->contact)
            ? ZatcaDocumentType::Standard
            : ZatcaDocumentType::Simplified;
    }

    public function resolveCreditMemo(CreditMemo $memo): ZatcaDocumentType
    {
        return $this->isStandardBuyer($memo->contact)
            ? ZatcaDocumentType::StandardCreditNote
            : ZatcaDocumentType::SimplifiedCreditNote;
    }

    private function isStandardBuyer(?Contact $contact): bool
    {
        $buyerVat = preg_replace('/\D+/', '', (string) ($contact?->tax_number ?? '')) ?: '';

        // Saudi VAT TRN is 15 digits — treat as B2B / standard document.
        return strlen($buyerVat) === 15;
    }
}
