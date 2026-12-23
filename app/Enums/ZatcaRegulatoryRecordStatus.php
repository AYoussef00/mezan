<?php

namespace App\Enums;

enum ZatcaRegulatoryRecordStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending verification'),
            self::Verified => __('Verified'),
            self::Rejected => __('Rejected'),
            self::Superseded => __('Superseded'),
        };
    }
}
