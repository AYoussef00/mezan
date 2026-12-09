<?php

namespace App\Hr\Enums;

enum AttendanceStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Remote = 'remote';
    case HalfDay = 'half_day';

    public function label(): string
    {
        return match ($this) {
            self::Present => __('Present'),
            self::Absent => __('Absent'),
            self::Remote => __('Remote'),
            self::HalfDay => __('Half day'),
        };
    }
}
