<?php

namespace App\Enums;

enum ZatcaDocumentType: string
{
    /** Simplified tax invoice (B2C) — reported after posting. */
    case Simplified = 'simplified';

    /** Standard tax invoice (B2B) — clearance before delivery (Phase 2). */
    case Standard = 'standard';

    public function label(): string
    {
        return match ($this) {
            self::Simplified => __('Simplified (B2C)'),
            self::Standard => __('Standard (B2B)'),
        };
    }

    /** UBL invoice type code (388 = tax invoice). */
    public function ublTypeCode(): string
    {
        return '388';
    }

    /** ZATCA invoice type transaction code (NNPNESB pattern). */
    public function transactionCode(): string
    {
        return match ($this) {
            self::Simplified => '0200000',
            self::Standard => '0100000',
        };
    }
}
