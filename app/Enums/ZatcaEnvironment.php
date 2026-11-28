<?php

namespace App\Enums;

enum ZatcaEnvironment: string
{
    case Simulation = 'simulation';
    case Production = 'production';

    public function label(): string
    {
        return match ($this) {
            self::Simulation => __('Simulation (sandbox)'),
            self::Production => __('Production'),
        };
    }
}
