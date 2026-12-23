<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\ZatcaChain;
use App\Models\ZatcaSubmissionLog;
use Illuminate\Support\Str;
use Throwable;

/**
 * Append-only record of each ZATCA step. Responses are reduced to status,
 * HTTP code and validation messages; XML, tokens and secrets never reach it.
 */
final class ZatcaAuditTrail
{
    private const SENSITIVE_KEYS = [
        'cleared_invoice', 'clearedInvoice', 'invoice', 'raw', 'binarySecurityToken',
        'secret', 'csid', 'private_key', 'certificate', 'authorization', 'Authorization',
    ];

    /**
     * @param  array<string, mixed>  $response
     */
    public function record(
        Invoice|CreditMemo $document,
        string $operation,
        ?ZatcaSubmissionStatus $from = null,
        ?ZatcaSubmissionStatus $to = null,
        ?ZatcaErrorClass $errorClass = null,
        ?int $httpStatus = null,
        ?string $message = null,
        array $response = [],
        ?ZatcaChain $chain = null,
    ): void {
        try {
            ZatcaSubmissionLog::query()->create([
                'company_id' => $document->company_id,
                'zatca_chain_id' => $chain?->id ?? $document->zatca_chain_id,
                'device_key' => $chain?->device_key ?? ($document->zatca_chain_id ? ZatcaChain::query()->whereKey($document->zatca_chain_id)->value('device_key') : null),
                'documentable_type' => $document->getMorphClass(),
                'documentable_id' => $document->getKey(),
                'document_uuid' => $document->uuid,
                'icv' => $document->zatca_icv,
                'operation' => $operation,
                'attempt' => (int) $document->zatca_attempts,
                'status_from' => $from?->value,
                'status_to' => $to?->value,
                'http_status' => $httpStatus,
                'error_class' => $errorClass?->value,
                'message' => $message !== null ? Str::limit($this->redactText($message), 990) : null,
                'response' => $response !== [] ? $this->redact($response) : null,
            ]);
        } catch (Throwable $e) {
            // The audit trail must never decide a submission's outcome.
            report($e);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redact(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::SENSITIVE_KEYS, true)) {
                continue;
            }

            $clean[$key] = match (true) {
                is_array($value) => $this->redact($value),
                is_string($value) => Str::limit($this->redactText($value), 500),
                default => $value,
            };
        }

        return $clean;
    }

    private function redactText(string $text): string
    {
        return (string) preg_replace('/[A-Za-z0-9+\/=]{120,}/', '[redacted]', $text);
    }
}
