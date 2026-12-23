<?php

namespace App\Enums;

/**
 * Lifecycle of one document's ZATCA submission.
 *
 * Pending/Queued → Processing → Submitted → Reported | Cleared | Rejected
 *                                         → Failed | SubmissionUnknown (retried)
 *                                         → RequiresManualIntervention
 *
 * A document enters the ICV/PIH chain on its way to Submitted, and stays in
 * it whatever ZATCA later answers.
 */
enum ZatcaSubmissionStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Submitted = 'submitted';
    case LocalOnly = 'local_only';
    case Reported = 'reported';
    case Cleared = 'cleared';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case SubmissionUnknown = 'submission_unknown';
    case RequiresManualIntervention = 'requires_manual_intervention';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending'),
            self::Queued => __('Queued for ZATCA'),
            self::Processing => __('Preparing for ZATCA'),
            self::Submitted => __('Sent to ZATCA'),
            self::LocalOnly => __('QR generated (not submitted)'),
            self::Reported => __('Reported to ZATCA'),
            self::Cleared => __('Cleared by ZATCA'),
            self::Rejected => __('Rejected by ZATCA'),
            self::Failed => __('ZATCA submission failed'),
            self::SubmissionUnknown => __('ZATCA response not received'),
            self::RequiresManualIntervention => __('ZATCA needs attention'),
            self::Skipped => __('Skipped'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::Pending, self::Queued, self::Processing, self::Submitted, self::SubmissionUnknown => 'amber',
            self::LocalOnly => 'zinc',
            self::Reported, self::Cleared => 'green',
            self::Failed, self::Rejected, self::RequiresManualIntervention => 'red',
            self::Skipped => 'zinc',
        };
    }

    /** No automatic step will change this status again. */
    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Reported,
            self::Cleared,
            self::Rejected,
            self::RequiresManualIntervention,
            self::LocalOnly,
        ], true);
    }

    /** A worker may pick the document up (subject to the lease). */
    public function isClaimable(): bool
    {
        return ! $this->isTerminal();
    }

    /** The queue should try again later. */
    public function isRetryable(): bool
    {
        return $this === self::Failed || $this === self::SubmissionUnknown;
    }

    /** @return list<string> */
    public static function claimableValues(): array
    {
        return array_values(array_map(
            fn (self $status) => $status->value,
            array_filter(self::cases(), fn (self $status) => $status->isClaimable()),
        ));
    }
}
