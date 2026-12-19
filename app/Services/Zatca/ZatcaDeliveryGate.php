<?php

namespace App\Services\Zatca;

use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaDocumentType;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\CreditMemo;
use App\Models\Invoice;

/**
 * Customer delivery rules for Saudi e-invoices.
 * Standard documents wait for clearance. Simplified documents wait for the QR.
 */
final class ZatcaDeliveryGate
{
    public static function invoiceMayBeDelivered(Invoice $invoice): bool
    {
        $invoice->loadMissing('company');

        if (! self::zatcaApplies($invoice->company) || $invoice->status === \App\Enums\InvoiceStatus::Draft) {
            return true;
        }

        if ($invoice->zatca_document_type?->isStandard()) {
            return $invoice->zatca_status === ZatcaSubmissionStatus::Cleared;
        }

        return filled($invoice->zatca_qr);
    }

    public static function creditMemoMayBeDelivered(CreditMemo $memo): bool
    {
        $memo->loadMissing('company');

        if (! self::zatcaApplies($memo->company) || $memo->status === \App\Enums\CreditMemoStatus::Draft) {
            return true;
        }

        $type = $memo->zatca_document_type;
        if ($type === ZatcaDocumentType::StandardCreditNote || $type?->isStandard()) {
            return $memo->zatca_status === ZatcaSubmissionStatus::Cleared;
        }

        return filled($memo->zatca_qr);
    }

    public static function denialMessage(): string
    {
        return __('This document cannot be delivered until ZATCA has cleared it.');
    }

    private static function zatcaApplies(?\App\Models\Company $company): bool
    {
        if ($company === null || ! config('zatca.enabled') || ! $company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
            return false;
        }

        return ZatcaCompanySettings::for($company)->enabled();
    }
}
