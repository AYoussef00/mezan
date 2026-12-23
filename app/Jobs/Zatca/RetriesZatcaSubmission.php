<?php

namespace App\Jobs\Zatca;

use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Services\Zatca\ZatcaAuditTrail;
use Throwable;

/**
 * Queue behaviour shared by the ZATCA submission jobs. A transient outcome
 * (Failed, SubmissionUnknown) releases the job back with backoff; the same
 * signed XML is resent on the next attempt. Unexpected errors are not caught
 * here, so the queue's own retry and failure handling applies.
 */
trait RetriesZatcaSubmission
{
    public int $timeout = 120;

    public function tries(): int
    {
        return max(1, (int) config('zatca.submission.max_attempts', 6));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return array_values(array_map('intval', (array) config('zatca.submission.backoff_seconds', [60, 300, 900, 1800, 3600])));
    }

    public function uniqueId(): string
    {
        return (string) $this->documentId();
    }

    public function uniqueFor(): int
    {
        return array_sum($this->backoff()) + 3600;
    }

    protected function settleAttempt(Invoice|CreditMemo $document): void
    {
        if ($document->zatca_status?->isRetryable() && $this->job !== null) {
            $backoff = $this->backoff();
            $this->release($backoff[min(max(0, $this->attempts() - 1), count($backoff) - 1)] ?? 60);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $document = $this->findDocument();
        if ($document === null || $document->zatca_status?->isTerminal()) {
            return;
        }

        $from = $document->zatca_status;
        $document->forceFill([
            'zatca_status' => ZatcaSubmissionStatus::RequiresManualIntervention->value,
            'zatca_error_class' => ZatcaErrorClass::RetriesExhausted->value,
            'zatca_lease_until' => null,
        ])->save();

        app(ZatcaAuditTrail::class)->record(
            $document,
            'retries_exhausted',
            $from,
            ZatcaSubmissionStatus::RequiresManualIntervention,
            ZatcaErrorClass::RetriesExhausted,
            message: $exception !== null ? class_basename($exception).': '.$exception->getMessage() : null,
        );
    }

    abstract protected function documentId(): int;

    abstract protected function findDocument(): Invoice|CreditMemo|null;
}
