<?php

namespace App\Enums;

/**
 * What a regulatory phase record rests on. An administrative verification has
 * no document behind it, so it can never be verified by the person who
 * submitted it.
 */
enum ZatcaEvidenceType: string
{
    case OfficialZatcaNotification = 'official_zatca_notification';
    case OfficialDocument = 'official_document';
    case DocumentedAdministrativeVerification = 'documented_administrative_verification';

    public function requiresFile(): bool
    {
        return $this !== self::DocumentedAdministrativeVerification;
    }

    public function label(): string
    {
        return match ($this) {
            self::OfficialZatcaNotification => __('Official ZATCA notification'),
            self::OfficialDocument => __('Official document'),
            self::DocumentedAdministrativeVerification => __('Documented administrative verification'),
        };
    }
}
