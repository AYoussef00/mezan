<?php

namespace App\Hr\Enums;

enum EmploymentStatus: string
{
    case Active = 'active';
    case OnLeave = 'on_leave';
    case Terminated = 'terminated';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::OnLeave => __('On leave'),
            self::Terminated => __('Terminated'),
        };
    }
}
