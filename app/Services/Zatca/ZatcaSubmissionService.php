<?php

namespace App\Services\Zatca;

use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\CreditMemo;
use App\Models\Invoice;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds, optionally XAdES-signs, and submits Saudi invoices to Fatoora.
 *
 * - Simplified (B2C): local QR always; Reporting when CSID is configured.
 * - Standard (B2B): requires CSID + XAdES; Clearance before customer delivery.
 */
final class ZatcaSubmissionService
{
    public function __construct(
        private readonly UblInvoiceBuilder $ubl,
        private readonly TlvQrEncoder $qr,
        private readonly FatooraClientFactory $clients,
        private readonly ZatcaDocumentTypeResolver $types,
        private readonly InvoiceHashCalculator $hashes,
        private readonly XadesInvoiceSigner $signer,
    ) {}

    public function processPostedInvoice(Invoice $invoice): Invoice
    {
        $invoice->loadMissing('company', 'lines.taxCode', 'contact');
        $company = $invoice->company;
        $settings = ZatcaCompanySettings::for($company);

        if (! config('zatca.enabled') || ! $company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
            return $this->mark($invoice, ZatcaSubmissionStatus::Skipped, ['reason' => 'jurisdiction_or_disabled']);
        }

        if (! $settings->isReadyForLocalQr()) {
            return $this->mark($invoice, ZatcaSubmissionStatus::Skipped, ['reason' => 'missing_vat_or_seller']);
        }

        if (in_array($invoice->zatca_status, [ZatcaSubmissionStatus::Reported, ZatcaSubmissionStatus::Cleared], true)) {
            return $invoice;
        }

        if ($this->canRetryStoredSubmission($invoice, $settings)) {
            $docType = $invoice->zatca_document_type ?? $this->types->resolve($invoice);

            return $docType->isStandard()
                ? $this->clear($invoice, $settings)
                : $this->report($invoice, $settings);
        }

        $docType = $this->types->resolve($invoice);
        $uuid = (string) ($invoice->uuid ?: Str::uuid());
        $invoice->forceFill(['uuid' => $uuid])->save();

        $submitting = $settings->isReadyForReporting();
        if ($submitting) {
            $reserved = $settings->reserveChain('invoice:'.$invoice->id);
            if ($reserved === null) {
                return $this->mark($invoice, ZatcaSubmissionStatus::Queued, [
                    'reason' => 'previous_invoice_awaiting_zatca',
                ]);
            }
            $icv = $reserved;
        } else {
            $icv = $settings->nextIcv();
        }
        $previousHash = $settings->previousInvoiceHash();

        $unsignedXml = $this->ubl->build($invoice, $settings, $docType, $icv, $previousHash);

        $signed = null;
        $invoiceHash = $this->hashes->hash($unsignedXml);
        $rawDigest = $this->hashes->rawDigest($unsignedXml);
        $signatureValue = null;
        $certificateBase64 = null;
        $xml = $unsignedXml;

        $canSign = $settings->isReadyForReporting()
            && filled($settings->privateKeyPem())
            && filled($settings->certificatePem());

        if ($canSign) {
            try {
                $signed = $this->signer->sign(
                    $unsignedXml,
                    (string) $settings->privateKeyPem(),
                    (string) $settings->certificatePem(),
                );
                $xml = $signed['xml'];
                $invoiceHash = $signed['invoice_hash'];
                $rawDigest = $signed['raw_digest'];
                $signatureValue = $signed['signature_value'];
                $certificateBase64 = $signed['certificate_base64'];
            } catch (Throwable $e) {
                report($e);

                if ($docType->isStandard()) {
                    return $this->mark($invoice, ZatcaSubmissionStatus::Failed, [
                        'reason' => 'signing_failed',
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        } elseif ($docType->isStandard()) {
            return $this->mark($invoice, ZatcaSubmissionStatus::Failed, [
                'reason' => 'standard_requires_csid',
                'message' => 'Standard (B2B) invoices require ZATCA CSID credentials and a signing certificate.',
            ]);
        }

        $timestamp = ($invoice->posted_at ? Carbon::parse($invoice->posted_at) : now())
            ->timezone($company->timezone ?: 'Asia/Riyadh')
            ->format('Y-m-d\TH:i:s\Z');

        $qrPayload = $this->qr->encode([
            'seller_name' => $settings->sellerName(),
            'vat_number' => (string) $settings->vatNumber(),
            'timestamp' => $timestamp,
            'invoice_total' => number_format(((int) $invoice->total_cents) / 100, 2, '.', ''),
            'vat_total' => number_format(((int) $invoice->tax_cents) / 100, 2, '.', ''),
            'invoice_hash' => $invoiceHash,
            'signature' => $signatureValue,
            'public_key' => $certificateBase64 !== null
                ? $this->ecdsaPublicKeyForQr((string) $settings->certificatePem())
                : null,
        ]);

        if ($signed !== null) {
            $xml = $this->embedQrReference($xml, $qrPayload);
        }

        $xmlPath = $this->storeXml($company->id, $invoice->id, $xml);

        $invoice->forceFill([
            'uuid' => $uuid,
            'zatca_document_type' => $docType,
            'zatca_icv' => $icv,
            'zatca_invoice_hash' => $invoiceHash,
            'zatca_previous_hash' => $previousHash,
            'zatca_qr' => $qrPayload,
            'zatca_xml_path' => $xmlPath,
        ])->save();

        if (! $settings->isReadyForReporting() || $signatureValue === null) {
            return $this->mark($invoice->fresh(), ZatcaSubmissionStatus::LocalOnly, [
                'reason' => $signatureValue === null ? 'unsigned_local_qr' : 'credentials_not_configured',
                'document_type' => $docType->value,
            ]);
        }

        return $docType->isStandard()
            ? $this->clear($invoice->fresh(), $settings)
            : $this->report($invoice->fresh(), $settings);
    }

    /**
     * Builds, optionally signs, and submits a posted credit memo (UBL type 381).
     */
    public function processPostedCreditMemo(CreditMemo $memo): CreditMemo
    {
        $memo->loadMissing('company', 'lines.taxCode', 'contact', 'sourceInvoice');
        $company = $memo->company;
        $settings = ZatcaCompanySettings::for($company);

        if (! config('zatca.enabled') || ! $company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
            return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Skipped, ['reason' => 'jurisdiction_or_disabled']);
        }

        if (! $settings->isReadyForLocalQr()) {
            return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Skipped, ['reason' => 'missing_vat_or_seller']);
        }

        if (in_array($memo->zatca_status, [ZatcaSubmissionStatus::Reported, ZatcaSubmissionStatus::Cleared], true)) {
            return $memo;
        }

        if ($this->canRetryStoredSubmission($memo, $settings)) {
            $docType = $memo->zatca_document_type ?? $this->types->resolveCreditMemo($memo);

            return $docType->isStandard()
                ? $this->clearCreditMemo($memo, $settings)
                : $this->reportCreditMemo($memo, $settings);
        }

        $docType = $this->types->resolveCreditMemo($memo);
        $uuid = (string) ($memo->uuid ?: Str::uuid());
        $memo->forceFill(['uuid' => $uuid])->save();

        $submitting = $settings->isReadyForReporting();
        if ($submitting) {
            $reserved = $settings->reserveChain('credit-memo:'.$memo->id);
            if ($reserved === null) {
                return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Queued, [
                    'reason' => 'previous_invoice_awaiting_zatca',
                ]);
            }
            $icv = $reserved;
        } else {
            $icv = $settings->nextIcv();
        }
        $previousHash = $settings->previousInvoiceHash();

        $unsignedXml = $this->ubl->buildCreditNote($memo, $settings, $docType, $icv, $previousHash);

        $signed = null;
        $invoiceHash = $this->hashes->hash($unsignedXml);
        $rawDigest = $this->hashes->rawDigest($unsignedXml);
        $signatureValue = null;
        $certificateBase64 = null;
        $xml = $unsignedXml;

        $canSign = $settings->isReadyForReporting()
            && filled($settings->privateKeyPem())
            && filled($settings->certificatePem());

        if ($canSign) {
            try {
                $signed = $this->signer->sign(
                    $unsignedXml,
                    (string) $settings->privateKeyPem(),
                    (string) $settings->certificatePem(),
                );
                $xml = $signed['xml'];
                $invoiceHash = $signed['invoice_hash'];
                $rawDigest = $signed['raw_digest'];
                $signatureValue = $signed['signature_value'];
                $certificateBase64 = $signed['certificate_base64'];
            } catch (Throwable $e) {
                report($e);

                if ($docType->isStandard()) {
                    return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Failed, [
                        'reason' => 'signing_failed',
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        } elseif ($docType->isStandard()) {
            return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Failed, [
                'reason' => 'standard_requires_csid',
                'message' => 'Standard (B2B) credit notes require ZATCA CSID credentials and a signing certificate.',
            ]);
        }

        $timestamp = ($memo->posted_at ? Carbon::parse($memo->posted_at) : now())
            ->timezone($company->timezone ?: 'Asia/Riyadh')
            ->format('Y-m-d\TH:i:s\Z');

        $qrPayload = $this->qr->encode([
            'seller_name' => $settings->sellerName(),
            'vat_number' => (string) $settings->vatNumber(),
            'timestamp' => $timestamp,
            'invoice_total' => number_format(((int) $memo->total_cents) / 100, 2, '.', ''),
            'vat_total' => number_format(((int) $memo->tax_cents) / 100, 2, '.', ''),
            'invoice_hash' => $invoiceHash,
            'signature' => $signatureValue,
            'public_key' => $certificateBase64 !== null
                ? $this->ecdsaPublicKeyForQr((string) $settings->certificatePem())
                : null,
        ]);

        if ($signed !== null) {
            $xml = $this->embedQrReference($xml, $qrPayload);
        }

        $xmlPath = $this->storeXml($company->id, $memo->id, $xml, 'credit-memo');

        $memo->forceFill([
            'uuid' => $uuid,
            'zatca_document_type' => $docType,
            'zatca_icv' => $icv,
            'zatca_invoice_hash' => $invoiceHash,
            'zatca_previous_hash' => $previousHash,
            'zatca_qr' => $qrPayload,
            'zatca_xml_path' => $xmlPath,
        ])->save();

        if (! $settings->isReadyForReporting() || $signatureValue === null) {
            return $this->markCreditMemo($memo->fresh(), ZatcaSubmissionStatus::LocalOnly, [
                'reason' => $signatureValue === null ? 'unsigned_local_qr' : 'credentials_not_configured',
                'document_type' => $docType->value,
            ]);
        }

        return $docType->isStandard()
            ? $this->clearCreditMemo($memo->fresh(), $settings)
            : $this->reportCreditMemo($memo->fresh(), $settings);
    }

    public function reportCreditMemo(CreditMemo $memo, ?ZatcaCompanySettings $settings = null): CreditMemo
    {
        return $this->submitCreditMemo($memo, $settings, clearance: false);
    }

    public function clearCreditMemo(CreditMemo $memo, ?ZatcaCompanySettings $settings = null): CreditMemo
    {
        return $this->submitCreditMemo($memo, $settings, clearance: true);
    }

    private function submitCreditMemo(CreditMemo $memo, ?ZatcaCompanySettings $settings, bool $clearance): CreditMemo
    {
        $memo->loadMissing('company');
        $settings ??= ZatcaCompanySettings::for($memo->company);

        $csid = $settings->csid();
        $secret = $settings->secret();
        $xmlPath = $memo->zatca_xml_path;

        if (! $csid || ! $secret || ! $xmlPath || ! $memo->zatca_invoice_hash || ! $memo->uuid) {
            return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Failed, [
                'reason' => 'missing_credentials_or_xml',
            ]);
        }

        try {
            $xml = Storage::disk((string) config('zatca.xml_disk', 'local'))->get($xmlPath);
            $client = $this->clients->make($settings->environment());
            $payload = [
                $csid,
                $secret,
                (string) $memo->zatca_invoice_hash,
                (string) $memo->uuid,
                base64_encode((string) $xml),
            ];

            $result = $clearance
                ? $client->clearInvoice(...$payload)
                : $client->reportInvoice(...$payload);

            $statusValue = strtoupper((string) $result['status']);
            $ok = empty($result['errors']) && (
                $statusValue === 'REPORTED'
                || $statusValue === 'CLEARED'
                || str_contains($statusValue, 'PASS')
            );

            if ($ok && ! empty($result['cleared_invoice'])) {
                $clearedXml = base64_decode((string) $result['cleared_invoice'], true);
                if (is_string($clearedXml) && $clearedXml !== '') {
                    Storage::disk((string) config('zatca.xml_disk', 'local'))->put($xmlPath, $clearedXml);
                }
            }

            $marked = $this->markCreditMemo(
                $memo,
                $ok
                    ? ($clearance ? ZatcaSubmissionStatus::Cleared : ZatcaSubmissionStatus::Reported)
                    : ZatcaSubmissionStatus::Failed,
                $result,
                submitted: $ok,
            );

            if ($ok) {
                $this->advanceAcceptedChain($settings, (int) $memo->zatca_icv, (string) $memo->zatca_invoice_hash);
            }

            return $marked;
        } catch (Throwable $e) {
            return $this->markCreditMemo($memo, ZatcaSubmissionStatus::Failed, [
                'reason' => 'exception',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function report(Invoice $invoice, ?ZatcaCompanySettings $settings = null): Invoice
    {
        return $this->submit($invoice, $settings, clearance: false);
    }

    public function clear(Invoice $invoice, ?ZatcaCompanySettings $settings = null): Invoice
    {
        return $this->submit($invoice, $settings, clearance: true);
    }

    private function submit(Invoice $invoice, ?ZatcaCompanySettings $settings, bool $clearance): Invoice
    {
        $invoice->loadMissing('company');
        $settings ??= ZatcaCompanySettings::for($invoice->company);

        $csid = $settings->csid();
        $secret = $settings->secret();
        $xmlPath = $invoice->zatca_xml_path;

        if (! $csid || ! $secret || ! $xmlPath || ! $invoice->zatca_invoice_hash || ! $invoice->uuid) {
            return $this->mark($invoice, ZatcaSubmissionStatus::Failed, [
                'reason' => 'missing_credentials_or_xml',
            ]);
        }

        try {
            $xml = Storage::disk((string) config('zatca.xml_disk', 'local'))->get($xmlPath);
            $client = $this->clients->make($settings->environment());
            $payload = [
                $csid,
                $secret,
                (string) $invoice->zatca_invoice_hash,
                (string) $invoice->uuid,
                base64_encode((string) $xml),
            ];

            $result = $clearance
                ? $client->clearInvoice(...$payload)
                : $client->reportInvoice(...$payload);

            $statusValue = strtoupper((string) $result['status']);
            $ok = empty($result['errors']) && (
                $statusValue === 'REPORTED'
                || $statusValue === 'CLEARED'
                || str_contains($statusValue, 'PASS')
            );

            if ($ok && ! empty($result['cleared_invoice'])) {
                $clearedXml = base64_decode((string) $result['cleared_invoice'], true);
                if (is_string($clearedXml) && $clearedXml !== '') {
                    Storage::disk((string) config('zatca.xml_disk', 'local'))->put($xmlPath, $clearedXml);
                }
            }

            $marked = $this->mark(
                $invoice,
                $ok
                    ? ($clearance ? ZatcaSubmissionStatus::Cleared : ZatcaSubmissionStatus::Reported)
                    : ZatcaSubmissionStatus::Failed,
                $result,
                submitted: $ok,
            );

            if ($ok) {
                $this->advanceAcceptedChain($settings, (int) $invoice->zatca_icv, (string) $invoice->zatca_invoice_hash);
            }

            return $marked;
        } catch (Throwable $e) {
            return $this->mark($invoice, ZatcaSubmissionStatus::Failed, [
                'reason' => 'exception',
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function canRetryStoredSubmission(Invoice|CreditMemo $document, ZatcaCompanySettings $settings): bool
    {
        return $settings->isReadyForReporting()
            && in_array($document->zatca_status, [ZatcaSubmissionStatus::Failed, ZatcaSubmissionStatus::Queued], true)
            && filled($document->zatca_xml_path)
            && filled($document->zatca_invoice_hash)
            && filled($document->uuid)
            && (int) $document->zatca_icv > 0;
    }

    private function advanceAcceptedChain(ZatcaCompanySettings $settings, int $icv, string $invoiceHash): void
    {
        $raw = base64_decode($invoiceHash, true);
        if (! is_string($raw) || $raw === '' || $icv < 1) {
            return;
        }

        $settings->advanceHashChain($icv, $this->hashes->previousInvoiceHashFromDigest($raw));
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function mark(Invoice $invoice, ZatcaSubmissionStatus $status, array $response = [], bool $submitted = false): Invoice
    {
        $invoice->forceFill([
            'zatca_status' => $status->value,
            'zatca_response' => $response,
            'zatca_submitted_at' => $submitted ? now() : $invoice->zatca_submitted_at,
        ])->save();

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function markCreditMemo(CreditMemo $memo, ZatcaSubmissionStatus $status, array $response = [], bool $submitted = false): CreditMemo
    {
        $memo->forceFill([
            'zatca_status' => $status->value,
            'zatca_response' => $response,
            'zatca_submitted_at' => $submitted ? now() : $memo->zatca_submitted_at,
        ])->save();

        return $memo->fresh();
    }

    private function storeXml(int $companyId, int $documentId, string $xml, string $prefix = 'invoice'): string
    {
        $disk = (string) config('zatca.xml_disk', 'local');
        $dir = trim((string) config('zatca.xml_directory', 'zatca/xml'), '/');
        $path = "{$dir}/{$companyId}/{$prefix}-{$documentId}.xml";

        Storage::disk($disk)->put($path, $xml);

        return $path;
    }

    /**
     * ZATCA QR tag 8 expects the ECDSA public key (uncompressed point), not the full certificate.
     */
    private function ecdsaPublicKeyForQr(string $certificatePem): ?string
    {
        $public = openssl_pkey_get_public($certificatePem);
        if ($public === false) {
            return null;
        }

        $details = openssl_pkey_get_details($public);
        $x = $details['ec']['x'] ?? null;
        $y = $details['ec']['y'] ?? null;
        if (! is_string($x) || ! is_string($y) || $x === '' || $y === '') {
            return null;
        }

        return base64_encode("\x04".$x.$y);
    }

    private function embedQrReference(string $xml, string $qrPayload): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;
        if (! @$doc->loadXML($xml) || $doc->documentElement === null) {
            return $xml;
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        foreach (iterator_to_array($xpath->query("//cac:AdditionalDocumentReference[cbc:ID='QR']") ?: []) as $existing) {
            $existing->parentNode?->removeChild($existing);
        }

        $qrRef = $doc->createElement('cac:AdditionalDocumentReference');
        $id = $doc->createElement('cbc:ID', 'QR');
        $qrRef->appendChild($id);
        $attach = $doc->createElement('cac:Attachment');
        $embedded = $doc->createElement('cbc:EmbeddedDocumentBinaryObject', $qrPayload);
        $embedded->setAttribute('mimeCode', 'text/plain');
        $attach->appendChild($embedded);
        $qrRef->appendChild($attach);

        $signature = $xpath->query('//cac:Signature')->item(0);
        $supplier = $xpath->query('//cac:AccountingSupplierParty')->item(0);
        $anchor = $signature ?? $supplier;
        if ($anchor !== null) {
            $doc->documentElement->insertBefore($qrRef, $anchor);
        } else {
            $doc->documentElement->appendChild($qrRef);
        }

        return $doc->saveXML() ?: $xml;
    }
}
