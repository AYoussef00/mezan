<?php

namespace App\Services\Zatca;

use App\Enums\CreditMemoStatus;
use App\Enums\InvoiceStatus;
use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaDocumentType;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaSubmissionLog;
use DOMDocument;
use DOMXPath;
use Throwable;

/**
 * Customer delivery rules for Saudi e-invoices.
 * Standard documents wait for clearance, or for a successful Reporting
 * submission made because the Clearance API answered 303 (E-invoicing
 * Detailed Technical Guidelines, FAQ pp. 70 and 77). Simplified documents
 * wait for the QR.
 */
final class ZatcaDeliveryGate
{
    public static function invoiceMayBeDelivered(Invoice $invoice): bool
    {
        $invoice->loadMissing('company');

        if (! self::zatcaApplies($invoice->company) || $invoice->status === InvoiceStatus::Draft) {
            return true;
        }

        if ($invoice->zatca_error_class === ZatcaErrorClass::RestoredCopy) {
            return false;
        }

        if ($invoice->zatca_document_type?->isStandard()) {
            return self::standardMayBeDelivered($invoice);
        }

        return filled($invoice->zatca_qr);
    }

    public static function creditMemoMayBeDelivered(CreditMemo $memo): bool
    {
        $memo->loadMissing('company');

        if (! self::zatcaApplies($memo->company) || $memo->status === CreditMemoStatus::Draft) {
            return true;
        }

        if ($memo->zatca_error_class === ZatcaErrorClass::RestoredCopy) {
            return false;
        }

        $type = $memo->zatca_document_type;
        if ($type === ZatcaDocumentType::StandardCreditNote || $type?->isStandard()) {
            return self::standardMayBeDelivered($memo);
        }

        return filled($memo->zatca_qr);
    }

    public static function denialMessage(): string
    {
        return __('This document cannot be delivered until ZATCA has cleared it.');
    }

    /**
     * A clearance-disabled document carries no ZATCA stamp, so it is only
     * delivered on evidence written when it happened: the flag on the stored
     * response, the fallback on the append-only audit trail, and the original
     * signed XML still intact and matching what the document shows.
     */
    private static function standardMayBeDelivered(Invoice|CreditMemo $document): bool
    {
        if ($document->zatca_status === ZatcaSubmissionStatus::Cleared) {
            return true;
        }

        return $document->zatca_status === ZatcaSubmissionStatus::Reported
            && $document->zatca_error_class === null
            && ($document->zatca_response['clearance_disabled'] ?? null) === true
            && filled($document->uuid)
            && filled($document->zatca_icv)
            && filled($document->zatca_qr)
            && self::fallbackWasAudited($document)
            && self::signedDocumentIntact($document);
    }

    private static function fallbackWasAudited(Invoice|CreditMemo $document): bool
    {
        $entries = fn () => ZatcaSubmissionLog::query()
            ->where('company_id', $document->company_id)
            ->where('documentable_type', $document->getMorphClass())
            ->where('documentable_id', $document->getKey())
            ->where('document_uuid', $document->uuid)
            ->where('icv', $document->zatca_icv);

        return $entries()->where('operation', 'clearance_disabled_fallback')->where('http_status', 303)->exists()
            && $entries()->where('operation', 'reported_clearance_disabled')->where('status_to', ZatcaSubmissionStatus::Reported->value)->exists();
    }

    private static function signedDocumentIntact(Invoice|CreditMemo $document): bool
    {
        $store = app(ZatcaDocumentStore::class);
        $artifact = $store->latest($document, ZatcaArtifact::KIND_SIGNED);

        if ($artifact === null
            || $artifact->path !== $document->zatca_xml_path
            || (int) $artifact->icv !== (int) $document->zatca_icv
            || $artifact->document_uuid !== $document->uuid) {
            return false;
        }

        try {
            $xml = $store->readVerified($artifact);

            return hash_equals((string) $document->zatca_invoice_hash, app(InvoiceHashCalculator::class)->hash($xml))
                && hash_equals((string) $document->zatca_qr, self::embeddedQr($xml));
        } catch (Throwable) {
            return false;
        }
    }

    private static function embeddedQr(string $xml): string
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET)) {
            return '';
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $nodes = $xpath->query("//cac:AdditionalDocumentReference[cbc:ID='QR']/cac:Attachment/cbc:EmbeddedDocumentBinaryObject");

        return $nodes !== false && $nodes->length === 1 ? trim((string) $nodes->item(0)?->textContent) : '';
    }

    private static function zatcaApplies(?Company $company): bool
    {
        if ($company === null || ! config('zatca.enabled') || ! $company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
            return false;
        }

        $settings = ZatcaCompanySettings::for($company);

        // Stripped credentials on a restored copy must not read as "ZATCA does
        // not apply here": its documents stay gated until it has onboarded.
        return $settings->enabled() || $settings->requiresFreshOnboarding();
    }
}
