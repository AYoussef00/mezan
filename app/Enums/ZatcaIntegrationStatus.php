<?php

namespace App\Enums;

/**
 * How far the company's Fatoora connection has got. Purely technical: it says
 * nothing about which regulatory phase applies.
 */
enum ZatcaIntegrationStatus: string
{
    case NotStarted = 'not_started';
    case Compliance = 'compliance';
    case Sandbox = 'sandbox';
    case Production = 'production';
    case Suspended = 'suspended';
    case RequiresOnboarding = 'requires_onboarding';

    public function label(): string
    {
        return match ($this) {
            self::RequiresOnboarding => __('Restored copy: new ZATCA onboarding required'),
            self::NotStarted => __('Not connected'),
            self::Compliance => __('Compliance checks'),
            self::Sandbox => __('Connected (test environment)'),
            self::Production => __('Connected (production)'),
            self::Suspended => __('Suspended'),
        };
    }
}
