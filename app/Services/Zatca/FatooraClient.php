<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin HTTP client for ZATCA Fatoora compliance CSID + simplified invoice reporting.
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
     * Report a signed simplified invoice (B2C) after posting.
     *
     * @return array{status: string, warnings: array<int, mixed>, errors: array<int, mixed>, raw: array<string, mixed>}
     */
    public function reportInvoice(string $csid, string $secret, string $invoiceHash, string $uuid, string $invoiceXmlBase64): array
    {
        $response = $this->http()
            ->withBasicAuth($csid, $secret)
            ->withHeaders([
                'Clearance-Status' => '0',
                'Accept-Version' => 'V2',
                'Accept-Language' => 'EN',
            ])
            ->post($this->url('/invoices/reporting/single'), [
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
                'raw' => $json,
            ];
        }

        return [
            'status' => (string) ($json['reportingStatus'] ?? $json['clearanceStatus'] ?? 'REPORTED'),
            'warnings' => (array) ($json['validationResults']['warningMessages'] ?? []),
            'errors' => (array) ($json['validationResults']['errorMessages'] ?? []),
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
