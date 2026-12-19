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
            statusKey: 'validationResults',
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
     * Report a signed simplified invoice (B2C) after posting.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, cleared_invoice?: string|null, raw: array<string, mixed>}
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
            successDefault: 'REPORTED',
        );
    }

    /**
     * Clear a signed standard invoice (B2B) before customer delivery.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, cleared_invoice?: string|null, raw: array<string, mixed>}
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
            successDefault: 'CLEARED',
        );
    }

    /**
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, cleared_invoice?: string|null, raw: array<string, mixed>}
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
        string $successDefault,
    ): array {
        $response = $this->http()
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
            ];
        }

        return [
            'status' => (string) ($json[$statusKey] ?? $json['reportingStatus'] ?? $json['clearanceStatus'] ?? $successDefault),
            'warnings' => (array) ($json['validationResults']['warningMessages'] ?? []),
            'errors' => (array) ($json['validationResults']['errorMessages'] ?? []),
            'cleared_invoice' => isset($json['clearedInvoice']) ? (string) $json['clearedInvoice'] : null,
            'raw' => $json,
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
