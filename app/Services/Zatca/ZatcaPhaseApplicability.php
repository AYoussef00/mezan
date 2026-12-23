<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaRegulatoryPhase;

/**
 * The phase that applies on one date, and why.
 */
final readonly class ZatcaPhaseApplicability
{
    public const BASIS_NO_VERIFIED_RECORD = 'no_verified_record';

    public const BASIS_RECORDED_UNKNOWN = 'recorded_unknown';

    public const BASIS_CONTRADICTORY = 'contradictory';

    public const BASIS_PHASE_1 = 'phase_1';

    public const BASIS_BEFORE_PHASE_2 = 'before_phase_2';

    public const BASIS_MANDATORY = 'mandatory';

    public const BASIS_VOLUNTARY = 'voluntary';

    public function __construct(
        public ZatcaRegulatoryPhase $phase,
        public string $basis,
        public ?int $recordId,
    ) {}
}
