<?php

namespace App\Enums;

enum ZatcaDocumentType: string
{
    /** Simplified tax invoice (B2C) — reported after posting. */
    case Simplified = 'simplified';

    /** Standard tax invoice (B2B) — clearance before delivery (Phase 2). */
    case Standard = 'standard';

    /** Simplified credit note (B2C). */
    case SimplifiedCreditNote = 'simplified_credit_note';

    /** Standard credit note (B2B). */
    case StandardCreditNote = 'standard_credit_note';

    public function label(): string
    {
        return match ($this) {
            self::Simplified => __('Simplified (B2C)'),
            self::Standard => __('Standard (B2B)'),
            self::SimplifiedCreditNote => __('Simplified credit note (B2C)'),
            self::StandardCreditNote => __('Standard credit note (B2B)'),
        };
    }

    /** UBL invoice type code (388 = tax invoice, 381 = credit note). */
    public function ublTypeCode(): string
    {
        return match ($this) {
            self::Simplified, self::Standard => '388',
            self::SimplifiedCreditNote, self::StandardCreditNote => '381',
        };
    }

    /** ZATCA invoice type transaction code (NNPNESB pattern). */
    public function transactionCode(): string
    {
        return match ($this) {
            self::Simplified, self::SimplifiedCreditNote => '0200000',
            self::Standard, self::StandardCreditNote => '0100000',
        };
    }

    public function isCreditNote(): bool
    {
        return match ($this) {
            self::SimplifiedCreditNote, self::StandardCreditNote => true,
            default => false,
        };
    }

    public function isStandard(): bool
    {
        return match ($this) {
            self::Standard, self::StandardCreditNote => true,
            default => false,
        };
    }
}
