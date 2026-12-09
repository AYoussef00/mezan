<?php

namespace App\Hr\Support;

use App\Enums\Country;
use App\Models\Company;

/**
 * Which company jurisdictions may use App\Hr payroll (Saudi now, Egypt next).
 *
 * Canadian payroll was removed from the product; do not route tenants back to it.
 */
final class HrPayrollJurisdiction
{
    /**
     * Countries with (or planned for) HR-module payroll.
     *
     * @return list<Country>
     */
    public static function supportedCountries(): array
    {
        return [
            Country::SaudiArabia,
            // Egypt is wired for future payroll packs once Country::Egypt ships
            // accounting defaults; until then Saudi is the live pack.
        ];
    }

    public static function supports(Company $company): bool
    {
        if (! $company->usesHr()) {
            return false;
        }

        $jurisdiction = $company->jurisdiction ?? null;

        return $jurisdiction instanceof Country
            && in_array($jurisdiction, self::supportedCountries(), true);
    }

    public static function packKey(Company $company): ?string
    {
        if (! self::supports($company)) {
            return null;
        }

        return match ($company->jurisdiction) {
            Country::SaudiArabia => 'sa',
            default => null,
        };
    }

    public static function label(Company $company): string
    {
        return match (self::packKey($company)) {
            'sa' => __('Saudi payroll'),
            'eg' => __('Egyptian payroll'),
            default => __('Payroll'),
        };
    }
}
