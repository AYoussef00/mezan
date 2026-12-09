<?php

namespace App\Hr\Enums;

enum PayRunStatus: string
{
    case Draft = 'draft';
    case Calculated = 'calculated';
    case Finalized = 'finalized';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Calculated => __('Calculated'),
            self::Finalized => __('Finalized'),
        };
    }

    public function isEditable(): bool
    {
        return $this !== self::Finalized;
    }
}
