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
    /** The only gateway each environment may talk to. */
    public const OFFICIAL_BASE_URLS = [
        'simulation' => 'https://gw-fatoora.zatca.gov.sa/e-invoicing/simulation',
        'production' => 'https://gw-fatoora.zatca.gov.sa/e-invoicing/core',
    ];

    public function __construct(
        private readonly ZatcaEnvironment $environment = ZatcaEnvironment::Simulation,
    ) {
        $this->baseUrl();
    }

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
     * Strict: redirects are not followed, and a sample passes only on a 2xx
     * whose validation status is PASS or WARNING, with no errors, and whose
     * document status is explicitly REPORTED (simplified) or CLEARED
     * (standard). Anything missing or unexpected is a failure.
     *
     * @return array{passed: bool, reason: string|null, http_status: int, validation_status: string|null, document_status: string|null, warnings: array<int, mixed>, errors: array<int, mixed>}
     */
    public function checkComplianceInvoice(string $csid, string $secret, string $invoiceHash, string $uuid, string $invoiceXmlBase64, bool $simplified): array
    {
        $response = $this->http()
            ->withoutRedirecting()
            ->withBasicAuth($csid, $secret)
            ->withHeaders(['Accept-Version' => 'V2', 'Accept-Language' => 'EN'])
            ->post($this->url('/compliance/invoices'), [
                'invoiceHash' => $invoiceHash,
                'uuid' => $uuid,
                'invoice' => $invoiceXmlBase64,
            ]);

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $results = is_array($json['validationResults'] ?? null) ? $json['validationResults'] : [];
        $validation = is_string($results['status'] ?? null) ? strtoupper($results['status']) : null;
        $statusKey = $simplified ? 'reportingStatus' : 'clearanceStatus';
        $document = is_string($json[$statusKey] ?? null) ? strtoupper($json[$statusKey]) : null;
        $errors = is_array($results['errorMessages'] ?? null) ? $results['errorMessages'] : [];
        $warnings = is_array($results['warningMessages'] ?? null) ? $results['warningMessages'] : [];

        $reason = match (true) {
            ! $response->successful() => 'http_'.$response->status(),
            $json === [] => 'unparseable_response',
            $errors !== [] => 'errors_returned',
            ! in_array($validation, ['PASS', 'WARNING'], true) => $validation === null ? 'missing_validation_status' : 'validation_status_'.strtolower($validation),
            $document !== ($simplified ? 'REPORTED' : 'CLEARED') => $document === null ? 'missing_'.$statusKey : $statusKey.'_'.strtolower($document),
            default => null,
        };

        return [
            'passed' => $reason === null,
            'reason' => $reason,
            'http_status' => $response->status(),
            'validation_status' => $validation,
            'document_status' => $document,
            'warnings' => $warnings,
            'errors' => $errors,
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
        return $this->baseUrl().$path;
    }

    /**
     * Checked before any request: Production only from a production
     * application, and each environment only at its official ZATCA gateway.
     */
    private function baseUrl(): string
    {
        if ($this->environment === ZatcaEnvironment::Production && ! app()->environment('production')) {
            throw new ZatcaEnvironmentBlocked('ZATCA Production requests are only allowed when the application runs in production.');
        }

        $base = rtrim(trim((string) config('zatca.environments.'.$this->environment->value.'.base_url')), '/');
        if ($base !== self::OFFICIAL_BASE_URLS[$this->environment->value]) {
            throw new ZatcaEnvironmentBlocked('The configured ZATCA '.$this->environment->value.' base URL is not the official ZATCA gateway for that environment.');
        }

        return $base;
    }

    private function http(): PendingRequest
    {
        return Http::timeout((int) config('zatca.http_timeout', 30))
            ->acceptJson()
            ->asJson();
    }
}
