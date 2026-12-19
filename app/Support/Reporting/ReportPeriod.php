<?php

namespace App\Support\Reporting;

use App\Enums\Country;
use App\Models\Company;
use App\Support\Locales;
use Carbon\CarbonImmutable;

/**
 * Localizes the period line printed under a report title.
 *
 * Report blades still build the English form ("as of 2026-12-31",
 * "2026-01-01 to 2026-12-31") so existing exports stay stable; the layout
 * translates the joining words and, outside English, prints the dates in the
 * company's short format.
 */
final class ReportPeriod
{
    public static function display(?string $period, ?Company $company = null): ?string
    {
        if ($period === null || $period === '') {
            return $period;
        }

        $dateFormat = $company?->jurisdiction->shortDateFormat() ?? 'd/m/Y';

        if (preg_match('/^as of (\d{4}-\d{2}-\d{2})(.*)$/s', $period, $matches) === 1) {
            return __('as of').' '.self::date($matches[1], $dateFormat, $company).$matches[2];
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2}) to (\d{4}-\d{2}-\d{2})(.*)$/s', $period, $matches) === 1) {
            return self::date($matches[1], $dateFormat, $company).' '.__('to').' '.self::date($matches[2], $dateFormat, $company).$matches[3];
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $period) === 1) {
            return self::date($period, $dateFormat, $company);
        }

        return $period;
    }

    private static function date(string $iso, string $dateFormat, ?Company $company): string
    {
        $local = app()->getLocale() !== 'en' || $company?->jurisdiction === Country::SaudiArabia;
        $gregorian = $local
            ? Locales::formatDate(CarbonImmutable::parse($iso), $dateFormat)
            : $iso;

        return Locales::withHijri($gregorian, $iso, $company);
    }
}
