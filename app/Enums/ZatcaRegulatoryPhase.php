<?php

namespace App\Enums;

/**
 * The ZATCA e-invoicing phase a company is subject to. Unknown is a real
 * state, never a synonym for Phase 1: it holds until the phase is verified.
 */
enum ZatcaRegulatoryPhase: string
{
    case Unknown = 'unknown';
    case Phase1 = 'phase_1';
    case Phase2 = 'phase_2';

    public function label(): string
    {
        return match ($this) {
            self::Unknown => __('Not yet verified'),
            self::Phase1 => __('Phase 1 (generation)'),
            self::Phase2 => __('Phase 2 (integration)'),
        };
    }
}
