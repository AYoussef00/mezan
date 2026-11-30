<?php

namespace App\Enums;

enum ZatcaSubmissionStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case LocalOnly = 'local_only';
    case Reported = 'reported';
    case Cleared = 'cleared';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending'),
            self::Queued => __('Queued for ZATCA'),
            self::LocalOnly => __('QR generated (not submitted)'),
            self::Reported => __('Reported to ZATCA'),
            self::Cleared => __('Cleared by ZATCA'),
            self::Failed => __('ZATCA submission failed'),
            self::Skipped => __('Skipped'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::Pending, self::Queued => 'amber',
            self::LocalOnly => 'zinc',
            self::Reported, self::Cleared => 'green',
            self::Failed => 'red',
            self::Skipped => 'zinc',
        };
    }
}
