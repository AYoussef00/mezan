<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaRegulatoryPhase;
use App\Enums\ZatcaRegulatoryRecordStatus;
use App\Models\Company;
use App\Models\ZatcaRegulatoryPhaseRecord;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Resolves which ZATCA phase applies to a company on a given date, from its
 * verified regulatory record alone. Fatoora credentials and onboarding state
 * are deliberately never consulted, and missing or contradictory facts
 * resolve to Unknown rather than to Phase 1.
 */
class ZatcaRegulatoryProfile
{
    public const DEFAULT_TIMEZONE = 'Asia/Riyadh';

    public function __construct(private readonly Company $company) {}

    public static function for(Company $company): self
    {
        return new self($company);
    }

    /**
     * The record currently in force: the newest verified version. Pending,
     * rejected and superseded records never govern.
     */
    public function current(): ?ZatcaRegulatoryPhaseRecord
    {
        return ZatcaRegulatoryPhaseRecord::query()
            ->where('company_id', $this->company->id)
            ->where('status', ZatcaRegulatoryRecordStatus::Verified->value)
            ->orderByDesc('version')
            ->first();
    }

    public function pending(): ?ZatcaRegulatoryPhaseRecord
    {
        return ZatcaRegulatoryPhaseRecord::query()
            ->where('company_id', $this->company->id)
            ->where('status', ZatcaRegulatoryRecordStatus::Pending->value)
            ->orderByDesc('version')
            ->first();
    }

    public function applicableOn(DateTimeInterface $issuedAt): ZatcaPhaseApplicability
    {
        return self::resolve($this->current(), $this->localDate($issuedAt));
    }

    /**
     * The issuance date as the company's calendar sees it.
     */
    public function localDate(DateTimeInterface $issuedAt): string
    {
        $zone = $this->company->timezone ?: self::DEFAULT_TIMEZONE;

        return CarbonImmutable::instance($issuedAt)->setTimezone($zone)->toDateString();
    }

    /**
     * @param  string  $date  Y-m-d in the company's timezone
     */
    public static function resolve(?ZatcaRegulatoryPhaseRecord $record, string $date): ZatcaPhaseApplicability
    {
        if ($record === null || $record->status !== ZatcaRegulatoryRecordStatus::Verified) {
            return new ZatcaPhaseApplicability(ZatcaRegulatoryPhase::Unknown, ZatcaPhaseApplicability::BASIS_NO_VERIFIED_RECORD, null);
        }

        $id = (int) $record->id;
        $unknown = fn (string $basis) => new ZatcaPhaseApplicability(ZatcaRegulatoryPhase::Unknown, $basis, $id);
        $mandatory = $record->phase_2_enforcement_date?->toDateString();
        $voluntary = $record->voluntary_phase_2_effective_date?->toDateString();

        if ($record->voluntary_phase_2_enabled !== ($voluntary !== null)) {
            return $unknown(ZatcaPhaseApplicability::BASIS_CONTRADICTORY);
        }

        return match ($record->regulatory_phase) {
            ZatcaRegulatoryPhase::Unknown => $unknown(ZatcaPhaseApplicability::BASIS_RECORDED_UNKNOWN),
            ZatcaRegulatoryPhase::Phase1 => ($mandatory === null && $voluntary === null)
                ? new ZatcaPhaseApplicability(ZatcaRegulatoryPhase::Phase1, ZatcaPhaseApplicability::BASIS_PHASE_1, $id)
                : $unknown(ZatcaPhaseApplicability::BASIS_CONTRADICTORY),
            ZatcaRegulatoryPhase::Phase2 => match (true) {
                $mandatory === null && $voluntary === null => $unknown(ZatcaPhaseApplicability::BASIS_CONTRADICTORY),
                $voluntary !== null && $date >= $voluntary && ($mandatory === null || $voluntary <= $mandatory) => new ZatcaPhaseApplicability(ZatcaRegulatoryPhase::Phase2, ZatcaPhaseApplicability::BASIS_VOLUNTARY, $id),
                $mandatory !== null && $date >= $mandatory => new ZatcaPhaseApplicability(ZatcaRegulatoryPhase::Phase2, ZatcaPhaseApplicability::BASIS_MANDATORY, $id),
                default => new ZatcaPhaseApplicability(ZatcaRegulatoryPhase::Phase1, ZatcaPhaseApplicability::BASIS_BEFORE_PHASE_2, $id),
            },
        };
    }
}
