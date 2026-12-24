<?php

namespace App\Services\Zatca;

use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaDocumentType;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaChain;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Builds, XAdES-signs and submits Saudi invoices and credit notes to Fatoora.
 *
 * - Simplified (B2C): local QR always; Reporting when CSID is configured.
 * - Standard (B2B): requires CSID + XAdES; Clearance before customer delivery.
 *
 * A document takes its ICV/PIH slot in the same transaction that signs and
 * stores it, so a failure before that commit consumes nothing. After commit
 * the document is part of the chain for good: whatever ZATCA answers, the
 * chain neither moves back nor waits, and retries resend the identical XML.
 */
final class ZatcaSubmissionService
{
    public function __construct(
        private readonly UblInvoiceBuilder $ubl,
        private readonly TlvQrEncoder $qr,
        private readonly FatooraClientFactory $clients,
        private readonly ZatcaDocumentTypeResolver $types,
        private readonly InvoiceHashCalculator $hashes,
        private readonly ZatcaInvoiceStamper $stamper,
        private readonly ZatcaChainLedger $ledger,
        private readonly ZatcaDocumentStore $store,
        private readonly ZatcaAuditTrail $audit,
        private readonly ClearedInvoiceValidator $clearedInvoices,
    ) {}

    public function processPostedInvoice(Invoice $invoice): Invoice
    {
        return $this->process($invoice);
    }

    /**
     * Builds, signs and submits a posted credit memo (UBL type 381).
     */
    public function processPostedCreditMemo(CreditMemo $memo): CreditMemo
    {
        return $this->process($memo);
    }

    /**
     * @template T of Invoice|CreditMemo
     *
     * @param  T  $document
     * @return T
     */
    private function process(Invoice|CreditMemo $document): Invoice|CreditMemo
    {
        $document = $this->reload($document);
        if ($document->zatca_status?->isTerminal()) {
            return $document;
        }

        $company = $document->company;
        $settings = ZatcaCompanySettings::for($company);

        // A restored copy belongs to the original company's EGS and is never
        // processed here, and a restored company issues nothing until it has
        // onboarded a device of its own. Nothing below may claim, chain, sign
        // or send for either.
        if ($document->zatca_error_class === ZatcaErrorClass::RestoredCopy) {
            return $document;
        }

        if ($settings->requiresFreshOnboarding()) {
            return $this->settle(
                $document,
                ZatcaSubmissionStatus::RequiresManualIntervention,
                'restored_company_requires_onboarding',
                ZatcaErrorClass::RestoredCompanyRequiresOnboarding,
                response: ['reason' => 'restored_company_requires_onboarding'],
            );
        }

        if ($document->zatca_chain_id === null) {
            if (! config('zatca.enabled') || ! $company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
                return $this->settle($document, ZatcaSubmissionStatus::Skipped, 'skipped', response: ['reason' => 'jurisdiction_or_disabled']);
            }

            if (! $settings->isReadyForLocalQr()) {
                return $this->settle($document, ZatcaSubmissionStatus::Skipped, 'skipped', response: ['reason' => 'missing_vat_or_seller']);
            }
        }

        if (! $this->claim($document)) {
            $this->audit->record($document, 'duplicate_execution_skipped', $document->zatca_status, $document->zatca_status);

            return $document;
        }

        $document = $this->reload($document);

        try {
            if ($document->zatca_attempts > $this->maxAttempts()) {
                return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'retries_exhausted', ZatcaErrorClass::RetriesExhausted);
            }

            if ($document->zatca_chain_id === null) {
                if (! $settings->isReadyForReporting()) {
                    return $this->keepLocal($document, $settings);
                }

                $document = $this->chainAndSign($document, $settings);
                if ($document->zatca_status !== ZatcaSubmissionStatus::Submitted) {
                    return $document;
                }
            }

            return $this->submit($document, $settings);
        } catch (Throwable $e) {
            $this->settle($this->reload($document), ZatcaSubmissionStatus::Failed, 'local_error', ZatcaErrorClass::LocalGeneration, message: $e->getMessage());

            throw $e;
        }
    }

    /**
     * Take a worker lease on the document. Only one worker can hold it; an
     * expired lease (dead worker) can be taken over.
     */
    private function claim(Invoice|CreditMemo $document): bool
    {
        $now = now();

        $claimed = $document->newQueryWithoutScopes()
            ->whereKey($document->getKey())
            ->where(fn ($q) => $q->whereNull('zatca_status')->orWhereIn('zatca_status', ZatcaSubmissionStatus::claimableValues()))
            ->where(fn ($q) => $q->whereNull('zatca_lease_until')->orWhere('zatca_lease_until', '<=', $now))
            ->update([
                'zatca_lease_until' => $now->copy()->addSeconds(max(30, (int) config('zatca.submission.lease_seconds', 300))),
                'zatca_attempts' => DB::raw('zatca_attempts + 1'),
                'zatca_status' => DB::raw("CASE WHEN zatca_chain_id IS NULL THEN '".ZatcaSubmissionStatus::Processing->value."' ELSE '".ZatcaSubmissionStatus::Submitted->value."' END"),
                'updated_at' => $now,
            ]);

        if ($claimed === 1) {
            $this->audit->record($this->reload($document), 'claimed', $document->zatca_status, null);
        }

        return $claimed === 1;
    }

    /**
     * No production credentials: generate the local QR only. Nothing enters
     * the chain, so the next invoice sees the same counter.
     */
    private function keepLocal(Invoice|CreditMemo $document, ZatcaCompanySettings $settings): Invoice|CreditMemo
    {
        $docType = $this->documentType($document);
        if ($docType->isStandard()) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'standard_requires_csid', ZatcaErrorClass::MissingCredentials, response: [
                'reason' => 'standard_requires_csid',
                'message' => 'Standard (B2B) documents require ZATCA CSID credentials and a signing certificate.',
            ]);
        }

        $uuid = $this->ensureUuid($document);
        $peek = $this->ledger->peek($document->company, $settings);
        $icv = $peek['icv'] + 1;
        $unsignedXml = $this->buildXml($document, $settings, $docType, $icv, $peek['previous_hash']);
        $invoiceHash = $this->hashes->hash($unsignedXml);
        $artifact = $this->store->put($document, ZatcaArtifact::KIND_UNSIGNED, $unsignedXml, $icv, $uuid);

        $document->forceFill([
            'zatca_document_type' => $docType,
            'zatca_icv' => $icv,
            'zatca_invoice_hash' => $invoiceHash,
            'zatca_previous_hash' => $peek['previous_hash'],
            'zatca_qr' => $this->qr->encode($this->qrFields($document, $settings) + ['invoice_hash' => $invoiceHash]),
            'zatca_xml_path' => $artifact->path,
        ])->save();

        return $this->settle($document, ZatcaSubmissionStatus::LocalOnly, 'local_only', response: [
            'reason' => 'credentials_not_configured',
            'document_type' => $docType->value,
        ]);
    }

    /**
     * Take the next ICV/PIH, sign, store and record the document as one unit.
     */
    private function chainAndSign(Invoice|CreditMemo $document, ZatcaCompanySettings $settings): Invoice|CreditMemo
    {
        $docType = $this->documentType($document);
        $uuid = $this->ensureUuid($document);
        $privateKey = $settings->privateKeyPem();
        $certificate = $settings->certificatePem();

        if (blank($privateKey) || blank($certificate)) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'signing_failed', ZatcaErrorClass::Signing, response: [
                'reason' => 'signing_key_unavailable',
            ]);
        }

        $chain = $this->ledger->active($document->company, $settings);

        try {
            $entry = DB::transaction(function () use ($document, $settings, $docType, $uuid, $privateKey, $certificate, $chain) {
                // Company row first, then the chain row: the order retirement
                // locks them in. The identity cannot change until commit.
                $this->assertDeviceUnchanged($document, $settings, $chain, lock: true);

                ['chain' => $locked, 'icv' => $icv, 'previous_hash' => $previousHash] = $this->ledger->lockNext($chain);

                $unsignedXml = $this->buildXml($document, $settings, $docType, $icv, $previousHash);

                try {
                    $stamped = $this->stamper->stamp($unsignedXml, (string) $privateKey, (string) $certificate, $this->qrFields($document, $settings), ! $docType->isStandard());
                } catch (Throwable $e) {
                    throw new ZatcaSigningFailed($e->getMessage(), previous: $e);
                }

                $artifact = $this->store->put($document, ZatcaArtifact::KIND_SIGNED, $stamped['xml'], $icv, $uuid);
                $entry = $this->ledger->append($locked, $icv, $previousHash, $document, $uuid, $stamped['invoice_hash']);

                $document->forceFill([
                    'zatca_document_type' => $docType,
                    'zatca_icv' => $icv,
                    'zatca_invoice_hash' => $stamped['invoice_hash'],
                    'zatca_previous_hash' => $previousHash,
                    'zatca_qr' => $stamped['qr'],
                    'zatca_xml_path' => $artifact->path,
                    'zatca_chain_id' => $locked->id,
                    'zatca_status' => ZatcaSubmissionStatus::Submitted->value,
                    'zatca_error_class' => null,
                ])->save();

                return $entry;
            });
        } catch (ZatcaSigningFailed $e) {
            report($e);

            return $this->settle($this->reload($document), ZatcaSubmissionStatus::RequiresManualIntervention, 'signing_failed', ZatcaErrorClass::Signing, message: $e->getMessage(), response: [
                'reason' => 'signing_failed',
            ]);
        } catch (ZatcaDeviceChanged) {
            // Nothing was chained or signed; once a new device is onboarded the
            // document can be resubmitted and takes its slot on that chain.
            return $this->settle($this->reload($document), ZatcaSubmissionStatus::RequiresManualIntervention, 'device_changed', ZatcaErrorClass::DeviceChanged, response: [
                'reason' => 'device_changed_before_signing',
            ]);
        }

        $document = $this->reload($document);
        $this->audit->record($document, 'chain_appended', ZatcaSubmissionStatus::Processing, ZatcaSubmissionStatus::Submitted, chain: $entry->chain);

        return $document;
    }

    /**
     * The identity this worker loaded is still the stored one, complete, and
     * the chain belongs to it. A retired or replaced device never signs or
     * sends. With $lock, the company row stays locked until commit.
     */
    private function assertDeviceUnchanged(Invoice|CreditMemo $document, ZatcaCompanySettings $settings, ZatcaChain $chain, bool $lock): void
    {
        $query = Company::withTrashed()->whereKey($document->company_id);
        $stored = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'settings']);
        $current = $stored !== null ? ZatcaCompanySettings::for($stored) : null;
        $identity = $settings->deviceIdentity();

        if ($current === null || $identity === null || $current->deviceIdentity() !== $identity
            || $current->deviceKey() !== $chain->device_key || $current->requiresFreshOnboarding()) {
            throw new ZatcaDeviceChanged;
        }
    }

    /**
     * Send the stored signed XML. Safe to repeat: it is always the same file.
     */
    private function submit(Invoice|CreditMemo $document, ZatcaCompanySettings $settings): Invoice|CreditMemo
    {
        $chain = ZatcaChain::query()->whereKey($document->zatca_chain_id)->where('company_id', $document->company_id)->first();
        try {
            if ($chain === null) {
                throw new ZatcaDeviceChanged;
            }
            $this->assertDeviceUnchanged($document, $settings, $chain, lock: false);
        } catch (ZatcaDeviceChanged) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'device_changed', ZatcaErrorClass::DeviceChanged, response: [
                'reason' => 'device_changed',
            ]);
        }

        $csid = $settings->csid();
        $secret = $settings->secret();
        if (! $settings->isReadyForReporting() || ! $csid || ! $secret) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'missing_credentials', ZatcaErrorClass::MissingCredentials, response: [
                'reason' => 'missing_credentials',
            ]);
        }

        try {
            $artifact = $this->store->latest($document, ZatcaArtifact::KIND_SIGNED)
                ?? $this->store->adoptLegacySigned($document, (string) $document->zatca_xml_path, (string) $document->zatca_invoice_hash, $this->hashes);
            $xml = $this->store->readVerified($artifact);
        } catch (ZatcaArtifactIntegrityException $e) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'artifact_integrity', ZatcaErrorClass::ArtifactIntegrity, message: $e->getMessage());
        }

        $clearance = ($document->zatca_document_type ?? $this->documentType($document))->isStandard();

        try {
            $client = $this->clients->make($settings->environment());
        } catch (ZatcaEnvironmentBlocked $e) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'environment_blocked', ZatcaErrorClass::EnvironmentBlocked, message: $e->getMessage());
        }
        $payload = [$csid, $secret, (string) $document->zatca_invoice_hash, (string) $document->uuid, base64_encode($xml)];

        $this->audit->record($document, $clearance ? 'clearance_sent' : 'reporting_sent', $document->zatca_status, ZatcaSubmissionStatus::Submitted, chain: $chain);

        try {
            $result = $clearance ? $client->clearInvoice(...$payload) : $client->reportInvoice(...$payload);
        } catch (Throwable $e) {
            // The request may have reached ZATCA; never treat this as a rejection.
            report($e);

            return $this->settle($document, ZatcaSubmissionStatus::SubmissionUnknown, 'outcome_unknown', ZatcaErrorClass::NetworkUnknown, message: class_basename($e).': '.$e->getMessage());
        }

        if ($clearance && (int) ($result['http_status'] ?? 0) === 303) {
            return $this->reportWhileClearanceDisabled($document, $client, $payload, $result, $xml, $chain);
        }

        return $this->applyResult($document, $result, $clearance, $xml);
    }

    /**
     * The Clearance API answers 303 while ZATCA has clearance switched off;
     * the standard document then goes to the Reporting API (E-invoicing
     * Detailed Technical Guidelines, FAQ pp. 70 and 77). The request is the
     * identical payload: same signed XML bytes, UUID, hash and credentials.
     *
     * @param  array<int, string>  $payload
     * @param  array<string, mixed>  $clearanceResult
     */
    private function reportWhileClearanceDisabled(Invoice|CreditMemo $document, FatooraClient $client, array $payload, array $clearanceResult, string $signedXml, ZatcaChain $chain): Invoice|CreditMemo
    {
        $this->audit->record(
            $document,
            'clearance_disabled_fallback',
            $document->zatca_status,
            ZatcaSubmissionStatus::Submitted,
            ZatcaErrorClass::ClearanceDisabled,
            303,
            'Clearance API answered 303; sending the same signed document to the Reporting API.',
            ['location' => $clearanceResult['location'] ?? null, 'errors' => $clearanceResult['errors'] ?? []],
            $chain,
        );

        try {
            $result = $client->reportInvoice(...$payload);
        } catch (Throwable $e) {
            report($e);

            return $this->settle($document, ZatcaSubmissionStatus::SubmissionUnknown, 'outcome_unknown', ZatcaErrorClass::NetworkUnknown, message: class_basename($e).': '.$e->getMessage(), response: ['clearance_disabled' => true]);
        }

        return $this->applyResult($document, ['clearance_disabled' => true] + $result, false, $signedXml);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function applyResult(Invoice|CreditMemo $document, array $result, bool $clearance, string $signedXml): Invoice|CreditMemo
    {
        $http = isset($result['http_status']) ? (int) $result['http_status'] : null;
        $statusValue = strtoupper(trim((string) ($result['status'] ?? '')));
        $hasErrors = ! empty($result['errors']);
        $successful = $http === null || ($http >= 200 && $http < 300);

        if ($successful) {
            $accepted = $clearance ? 'CLEARED' : 'REPORTED';
            $refused = $clearance ? 'NOT_CLEARED' : 'NOT_REPORTED';

            if ($statusValue === $accepted && ! $hasErrors) {
                return $clearance
                    ? $this->acceptClearance($document, $result, $signedXml, $http)
                    : $this->settle($document, ZatcaSubmissionStatus::Reported, ! empty($result['clearance_disabled']) ? 'reported_clearance_disabled' : 'reported', httpStatus: $http, response: $result, submitted: true);
            }

            if ($statusValue === $refused) {
                return $this->settle($document, ZatcaSubmissionStatus::Rejected, 'rejected', ZatcaErrorClass::Validation, httpStatus: $http, response: $result);
            }

            // A 2xx that neither accepts nor refuses cleanly: do not guess.
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'invalid_response', ZatcaErrorClass::InvalidResponse, httpStatus: $http, message: 'ZATCA answered '.$http.' without a clear '.($clearance ? 'clearance' : 'reporting').' outcome.', response: $this->responseForReview($result));
        }

        [$status, $errorClass] = match (true) {
            $http === 400 => [ZatcaSubmissionStatus::Rejected, ZatcaErrorClass::Validation],
            $http === 401, $http === 403 => [ZatcaSubmissionStatus::RequiresManualIntervention, ZatcaErrorClass::Authentication],
            $http === 409 => [ZatcaSubmissionStatus::RequiresManualIntervention, ZatcaErrorClass::Conflict],
            $http === 429 => [ZatcaSubmissionStatus::Failed, ZatcaErrorClass::RateLimited],
            $http >= 500 => [ZatcaSubmissionStatus::SubmissionUnknown, ZatcaErrorClass::ServerError],
            default => [ZatcaSubmissionStatus::RequiresManualIntervention, ZatcaErrorClass::HttpClient],
        };

        return $this->settle($document, $status, $status === ZatcaSubmissionStatus::Rejected ? 'rejected' : 'submission_failed', $errorClass, httpStatus: $http, response: $result);
    }

    /**
     * A clearance only counts once ZATCA has returned the stamped document
     * and it is verifiably the one that was sent. Anything less goes to a
     * person: it is not Cleared, not delivered, and not retried automatically.
     *
     * @param  array<string, mixed>  $result
     */
    private function acceptClearance(Invoice|CreditMemo $document, array $result, string $signedXml, ?int $http): Invoice|CreditMemo
    {
        $check = $this->clearedInvoices->validate($result['cleared_invoice'] ?? null, $signedXml, (string) $document->zatca_invoice_hash);

        if ($check['problem'] !== null) {
            return $this->settle($document, ZatcaSubmissionStatus::RequiresManualIntervention, 'invalid_clearance_response', ZatcaErrorClass::InvalidResponse, httpStatus: $http, message: $check['problem'], response: $this->responseForReview($result));
        }

        $cleared = $this->store->put($document, ZatcaArtifact::KIND_CLEARED, (string) $check['xml'], $document->zatca_icv, $document->uuid);
        // The cleared copy is the one handed to the buyer; the signed original stays on disk.
        $document->forceFill(['zatca_xml_path' => $cleared->path])->save();

        return $this->settle($document, ZatcaSubmissionStatus::Cleared, 'cleared', httpStatus: $http, response: $result, submitted: true);
    }

    /**
     * What a reviewer needs to reconcile with ZATCA: the answer as received,
     * minus the returned document itself, which is fingerprinted instead.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function responseForReview(array $result): array
    {
        $body = (array) ($result['raw'] ?? []);
        $returned = $result['cleared_invoice'] ?? null;
        unset($body['clearedInvoice']);

        return array_filter([
            'status' => $result['status'] ?? null,
            'warnings' => $result['warnings'] ?? [],
            'errors' => $result['errors'] ?? [],
            'zatca_body' => $body,
            'cleared_invoice_sha256' => is_string($returned) && $returned !== '' ? hash('sha256', $returned) : null,
            'clearance_disabled' => $result['clearance_disabled'] ?? null,
        ], fn ($value) => $value !== null);
    }

    /**
     * Record the outcome, release the lease and write the audit entry.
     *
     * @param  array<string, mixed>  $response
     */
    private function settle(
        Invoice|CreditMemo $document,
        ZatcaSubmissionStatus $status,
        string $operation,
        ?ZatcaErrorClass $errorClass = null,
        ?int $httpStatus = null,
        ?string $message = null,
        array $response = [],
        bool $submitted = false,
    ): Invoice|CreditMemo {
        $from = $document->zatca_status;
        $stored = $this->audit->redact($response);
        if ($errorClass !== null) {
            $stored += ['error_class' => $errorClass->value];
        }
        if ($message !== null && ! isset($stored['message'])) {
            $stored['message'] = Str::limit($message, 500);
        }
        if ($httpStatus !== null) {
            $stored['http_status'] = $httpStatus;
        }

        $document->forceFill([
            'zatca_status' => $status->value,
            'zatca_response' => $stored,
            'zatca_error_class' => $errorClass?->value,
            'zatca_lease_until' => null,
            'zatca_submitted_at' => $submitted ? now() : $document->zatca_submitted_at,
        ])->save();

        $document = $this->reload($document);
        $this->audit->record($document, $operation, $from, $status, $errorClass, $httpStatus, $message, $response);

        return $document;
    }

    private function documentType(Invoice|CreditMemo $document): ZatcaDocumentType
    {
        return $document->zatca_document_type ?? ($document instanceof CreditMemo
            ? $this->types->resolveCreditMemo($document)
            : $this->types->resolve($document));
    }

    private function ensureUuid(Invoice|CreditMemo $document): string
    {
        if (blank($document->uuid)) {
            $document->forceFill(['uuid' => (string) Str::uuid()])->save();
        }

        return (string) $document->uuid;
    }

    private function buildXml(Invoice|CreditMemo $document, ZatcaCompanySettings $settings, ZatcaDocumentType $docType, int $icv, string $previousHash): string
    {
        return $document instanceof CreditMemo
            ? $this->ubl->buildCreditNote($document, $settings, $docType, $icv, $previousHash)
            : $this->ubl->build($document, $settings, $docType, $icv, $previousHash);
    }

    /**
     * @return array{seller_name: string, vat_number: string, timestamp: string, invoice_total: string, vat_total: string}
     */
    private function qrFields(Invoice|CreditMemo $document, ZatcaCompanySettings $settings): array
    {
        $date = $document instanceof CreditMemo ? $document->credit_memo_date : $document->invoice_date;

        return [
            'seller_name' => $settings->sellerName(),
            'vat_number' => (string) $settings->vatNumber(),
            'timestamp' => $this->qrTimestamp($date, $document->posted_at, $document->company->timezone),
            'invoice_total' => number_format(((int) $document->total_cents) / 100, 2, '.', ''),
            'vat_total' => number_format(((int) $document->tax_cents) / 100, 2, '.', ''),
        ];
    }

    /**
     * @template T of Invoice|CreditMemo
     *
     * @param  T  $document
     * @return T
     */
    private function reload(Invoice|CreditMemo $document): Invoice|CreditMemo
    {
        $fresh = $document->newQueryWithoutScopes()->whereKey($document->getKey())->first()
            ?? throw new RuntimeException('ZATCA document disappeared while processing.');

        return $fresh->load($document instanceof CreditMemo
            ? ['company', 'lines.taxCode', 'contact', 'sourceInvoice']
            : ['company', 'lines.taxCode', 'contact']);
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('zatca.submission.max_attempts', 6));
    }

    /**
     * QR tag 3 must match the XML IssueDate + IssueTime (company local time).
     */
    private function qrTimestamp(mixed $documentDate, mixed $postedAt, ?string $timezone): string
    {
        $time = ($postedAt ? Carbon::parse($postedAt) : now())->timezone($timezone ?: 'Asia/Riyadh');

        return Carbon::parse($documentDate)->format('Y-m-d').'T'.$time->format('H:i:s');
    }
}
