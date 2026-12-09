<?php

namespace App\Hr\Enums;

enum IdDocumentType: string
{
    case NationalId = 'national_id';
    case Iqama = 'iqama';

    public function label(): string
    {
        return match ($this) {
            self::NationalId => __('National ID'),
            self::Iqama => __('Iqama'),
        };
    }
}
