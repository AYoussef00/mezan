<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin HTTP client for ZATCA Fatoora: compliance CSID, B2C reporting, B2B clearance.
 */
class FatooraClient
{
    public function __construct(
        private readonly ZatcaEnvironment $environment = ZatcaEnvironment::Simulation,
    ) {}

    /**
     * Exchange a CSR + OTP for a compliance CSID (onboarding step 1).
     *
     * @return array{request_id?: string, binarySecurityToken?: string, secret?: string, raw: array<string, mixed>}
     */
    public function requestComplianceCsid(string $csrBase64, string $otp): array
    {
        $response = $this->http()
            ->withHeaders(['OTP' => $otp, 'Accept-Version' => 'V2'])
            ->post($this->url('/compliance'), [
                'csr' => $csrBase64,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('ZATCA compliance CSID request failed: '.$response->body());
        }

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];

        return [
            'request_id' => $json['requestID'] ?? $json['requestId'] ?? null,
            'binarySecurityToken' => $json['binarySecurityToken'] ?? null,
            'secret' => $json['secret'] ?? null,
            'raw' => $json,
        ];
    }

    /**
     * Submit a signed sample invoice to the compliance checks that precede a production CSID.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, raw: array<string, mixed>}
     */
    public function checkComplianceInvoice(string $csid, string $secret, string $invoiceHash, string $uuid, string $invoiceXmlBase64): array
    {
        $result = $this->submitInvoice(
            path: '/compliance/invoices',
            clearanceStatus: '0',
            csid: $csid,
            secret: $secret,
            invoiceHash: $invoiceHash,
            uuid: $uuid,
            invoiceXmlBase64: $invoiceXmlBase64,
            statusKey: 'complianceStatus',
            successDefault: 'PASS',
        );

        return [
            'status' => $result['status'],
            'warnings' => $result['warnings'],
            'errors' => $result['errors'],
            'raw' => $result['raw'],
        ];
    }

    /**
     * Exchange a passed compliance CSID for the production CSID.
     *
     * @return array{request_id?: string, binarySecurityToken?: string, secret?: string, raw: array<string, mixed>}
     */
    public function requestProductionCsid(string $complianceCsid, string $complianceSecret, string $complianceRequestId): array
    {
        $response = $this->http()
            ->withBasicAuth($complianceCsid, $complianceSecret)
            ->withHeaders(['Accept-Version' => 'V2'])
            ->post($this->url('/production/csids'), [
                'compliance_request_id' => $complianceRequestId,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('ZATCA production CSID request failed: '.$response->body());
        }

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];

        return [
            'request_id' => $json['requestID'] ?? $json['requestId'] ?? null,
            'binarySecurityToken' => $json['binarySecurityToken'] ?? null,
            'secret' => $json['secret'] ?? null,
            'raw' => $json,
        ];
    }

    /**
     * Report a signed invoice: simplified (B2C) documents, or standard ones
     * while ZATCA has clearance switched off.
     *
     * The answer is returned as ZATCA gave it: redirects are not followed and
     * a missing reportingStatus stays empty rather than counting as success.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, cleared_invoice?: string|null, raw: array<string, mixed>, http_status?: int, location?: string|null}
     */
    public function reportInvoice(string $csid, string $secret, string $invoiceHash, string $uuid, string $invoiceXmlBase64): array
    {
        return $this->submitInvoice(
            path: '/invoices/reporting/single',
            clearanceStatus: '0',
            csid: $csid,
            secret: $secret,
            invoiceHash: $invoiceHash,
            uuid: $uuid,
            invoiceXmlBase64: $invoiceXmlBase64,
            statusKey: 'reportingStatus',
            successDefault: null,
        );
    }

    /**
     * Clear a signed standard invoice (B2B) before customer delivery.
     *
     * The answer is returned as ZATCA gave it: a 303 (clearance switched off)
     * is not followed and a missing clearanceStatus stays empty.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, cleared_invoice?: string|null, raw: array<string, mixed>, http_status?: int, location?: string|null}
     */
    public function clearInvoice(string $csid, string $secret, string $invoiceHash, string $uuid, string $invoiceXmlBase64): array
    {
        return $this->submitInvoice(
            path: '/invoices/clearance/single',
            clearanceStatus: '1',
            csid: $csid,
            secret: $secret,
            invoiceHash: $invoiceHash,
            uuid: $uuid,
            invoiceXmlBase64: $invoiceXmlBase64,
            statusKey: 'clearanceStatus',
            successDefault: null,
        );
    }

    /**
     * With no $successDefault the call is strict: redirects are not followed
     * and only $statusKey counts as the outcome.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, cleared_invoice?: string|null, raw: array<string, mixed>, http_status?: int, location?: string|null}
     */
    private function submitInvoice(
        string $path,
        string $clearanceStatus,
        string $csid,
        string $secret,
        string $invoiceHash,
        string $uuid,
        string $invoiceXmlBase64,
        string $statusKey,
        ?string $successDefault,
    ): array {
        $strict = $successDefault === null;
        $request = $this->http();
        if ($strict) {
            $request->withoutRedirecting();
        }

        $response = $request
            ->withBasicAuth($csid, $secret)
            ->withHeaders([
                'Clearance-Status' => $clearanceStatus,
                'Accept-Version' => 'V2',
                'Accept-Language' => 'EN',
            ])
            ->post($this->url($path), [
                'invoiceHash' => $invoiceHash,
                'uuid' => $uuid,
                'invoice' => $invoiceXmlBase64,
            ]);

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? ['body' => $response->body()];

        if (! $response->successful()) {
            return [
                'status' => 'ERROR',
                'warnings' => (array) ($json['validationResults']['warningMessages'] ?? []),
                'errors' => (array) ($json['validationResults']['errorMessages'] ?? [$response->body()]),
                'cleared_invoice' => null,
                'raw' => $json,
                'http_status' => $response->status(),
                'location' => $response->header('Location') ?: null,
            ];
        }

        $status = $strict
            ? ($json[$statusKey] ?? '')
            : ($json[$statusKey] ?? $json['reportingStatus'] ?? $json['clearanceStatus'] ?? $json['validationResults']['status'] ?? $successDefault);

        return [
            'status' => is_scalar($status) ? (string) $status : (string) $successDefault,
            'warnings' => (array) ($json['validationResults']['warningMessages'] ?? []),
            'errors' => (array) ($json['validationResults']['errorMessages'] ?? []),
            'cleared_invoice' => isset($json['clearedInvoice']) && is_string($json['clearedInvoice']) ? $json['clearedInvoice'] : null,
            'raw' => $json,
            'http_status' => $response->status(),
            'location' => $response->header('Location') ?: null,
        ];
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('zatca.environments.'.$this->environment->value.'.base_url'), '/');

        return $base.$path;
    }

    private function http(): PendingRequest
    {
        return Http::timeout((int) config('zatca.http_timeout', 30))
            ->acceptJson()
            ->asJson();
    }
}
