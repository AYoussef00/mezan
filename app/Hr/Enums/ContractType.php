<?php

namespace App\Hr\Enums;

enum ContractType: string
{
    case FullTime = 'full_time';
    case PartTime = 'part_time';
    case Temporary = 'temporary';
    case Contractor = 'contractor';

    public function label(): string
    {
        return match ($this) {
            self::FullTime => __('Full time'),
            self::PartTime => __('Part time'),
            self::Temporary => __('Temporary'),
            self::Contractor => __('Contractor'),
        };
    }
}
