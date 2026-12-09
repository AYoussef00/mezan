<?php

namespace App\Hr\Enums;

enum CustodyAssignmentStatus: string
{
    case Assigned = 'assigned';
    case Returned = 'returned';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Assigned => __('Assigned'),
            self::Returned => __('Returned'),
            self::Lost => __('Lost'),
        };
    }
}
