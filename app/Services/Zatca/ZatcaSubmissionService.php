<?php

namespace App\Services\Zatca;

use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaDocumentType;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prepares simplified-invoice ZATCA artefacts (UUID, XML, hash, QR) and optionally
 * reports them to Fatoora when production/simulation credentials are configured.
 */
final class ZatcaSubmissionService
{
    public function __construct(
        private readonly SimplifiedUblBuilder $ubl,
        private readonly TlvQrEncoder $qr,
        private readonly FatooraClientFactory $clients,
    ) {}

    /**
     * Generate local QR (+ XML/hash) for a posted Saudi invoice. Reports to Fatoora
     * when the company has enabled ZATCA and stored a CSID.
     */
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

        $uuid = (string) ($invoice->uuid ?: Str::uuid());
        $icv = $settings->nextIcv();
        $previousHash = $settings->previousInvoiceHash();

        $xml = $this->ubl->build($invoice, $settings, $icv, $previousHash);
        $hash = $this->ubl->invoiceHash($xml);

        $timestamp = ($invoice->posted_at ? Carbon::parse($invoice->posted_at) : now())
            ->timezone($company->timezone ?: 'Asia/Riyadh')
            ->format('Y-m-d\TH:i:s\Z');

        $qrPayload = $this->qr->encode([
            'seller_name' => $settings->sellerName(),
            'vat_number' => (string) $settings->vatNumber(),
            'timestamp' => $timestamp,
            'invoice_total' => number_format(((int) $invoice->total_cents) / 100, 2, '.', ''),
            'vat_total' => number_format(((int) $invoice->tax_cents) / 100, 2, '.', ''),
            'invoice_hash' => $hash,
        ]);

        $xmlPath = $this->storeXml($company->id, $invoice->id, $xml);

        $invoice->forceFill([
            'uuid' => $uuid,
            'zatca_document_type' => ZatcaDocumentType::Simplified->value,
            'zatca_icv' => $icv,
            'zatca_invoice_hash' => $hash,
            'zatca_previous_hash' => $previousHash,
            'zatca_qr' => $qrPayload,
            'zatca_xml_path' => $xmlPath,
        ])->save();

        $settings->advanceHashChain($icv, $hash);

        if (! $settings->isReadyForReporting()) {
            return $this->mark($invoice->fresh(), ZatcaSubmissionStatus::LocalOnly, [
                'reason' => 'credentials_not_configured',
            ]);
        }

        return $this->report($invoice->fresh(), $settings);
    }

    public function report(Invoice $invoice, ?ZatcaCompanySettings $settings = null): Invoice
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
            $result = $client->reportInvoice(
                $csid,
                $secret,
                (string) $invoice->zatca_invoice_hash,
                (string) $invoice->uuid,
                base64_encode((string) $xml),
            );

            $ok = strtoupper((string) $result['status']) === 'REPORTED'
                || empty($result['errors']);

            return $this->mark(
                $invoice,
                $ok ? ZatcaSubmissionStatus::Reported : ZatcaSubmissionStatus::Failed,
                $result,
                submitted: $ok,
            );
        } catch (Throwable $e) {
            return $this->mark($invoice, ZatcaSubmissionStatus::Failed, [
                'reason' => 'exception',
                'message' => $e->getMessage(),
            ]);
        }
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

    private function storeXml(int $companyId, int $invoiceId, string $xml): string
    {
        $disk = (string) config('zatca.xml_disk', 'local');
        $dir = trim((string) config('zatca.xml_directory', 'zatca/xml'), '/');
        $path = "{$dir}/{$companyId}/invoice-{$invoiceId}.xml";

        Storage::disk($disk)->put($path, $xml);

        return $path;
    }
}
