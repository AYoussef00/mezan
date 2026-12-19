<?php

namespace App\Support\Reporting;

use App\Models\Company;
use App\Support\Locales;
use Carbon\CarbonImmutable;

/**
 * The "Generated …" stamp every exported report carries.
 *
 * Reports are read by the people keeping the books, so the stamp belongs in the
 * company's own timezone — the same one `Company::currentDateTime()` uses to
 * default transaction dates. Exporting at 2:34pm Pacific must not print
 * "21:34". A PDF layout that only knows its report group (multi-company), and
 * anything rendered off the request, falls back to the company bound for the
 * render (ReportRenderer and the tenant middleware both bind one) and finally
 * to the app timezone.
 */
final class GeneratedAt
{
    public static function for(?Company $company = null): CarbonImmutable
    {
        $company ??= app()->bound('current_company') ? app('current_company') : null;

        return $company instanceof Company
            ? $company->currentDateTime()
            : CarbonImmutable::now();
    }

    /**
     * The stamp as printed on a report. English stays 'Y-m-d H:i' so existing
     * exports and tests keep a stable shape; other languages print the
     * company's short date plus 24-hour time, company-local.
     */
    public static function label(?Company $company = null): string
    {
        $stamp = self::for($company);
        $company ??= app()->bound('current_company') ? app('current_company') : null;
        $resolved = $company instanceof Company ? $company : null;

        if (app()->getLocale() === 'en' && $resolved?->jurisdiction !== \App\Enums\Country::SaudiArabia) {
            return $stamp->format('Y-m-d H:i');
        }

        return Locales::displayDate($stamp->toDateString(), $resolved).' '.$stamp->format('H:i');
    }
}
