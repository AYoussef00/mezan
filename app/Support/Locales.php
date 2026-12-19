<?php

namespace App\Support;

use App\Enums\Country;
use App\Models\Company;
use App\Models\Contact;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\App;

/**
 * Application locales. UI language is per-user (or a guest cookie); customer
 * documents use the contact's locale, then the organization's, then English.
 *
 * Stored codes are short (`en`, `fr`, `ar`). ICU / NumberFormatter / Carbon get
 * the regional tag (`en_CA`, `fr_CA`, `ar`) via {@see icu()}.
 */
final class Locales
{
    public const COOKIE = 'll_locale';

    public const QUERY = 'lang';

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        /** @var list<string> $codes */
        $codes = config('app.supported_locales', ['en', 'fr', 'ar']);

        return $codes;
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && $locale !== '' && in_array($locale, self::codes(), true);
    }

    public static function canonicalize(?string $locale): string
    {
        return self::isSupported($locale) ? $locale : (string) config('app.fallback_locale', 'en');
    }

    /**
     * Native-script label for pickers (not wrapped in __() — the name of a
     * language should stay in that language).
     */
    public static function label(string $locale): string
    {
        return match ($locale) {
            'en' => 'English',
            'fr' => 'Français',
            'ar' => 'العربية',
            default => $locale,
        };
    }

    /**
     * @return array<string, string> code => label
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::codes() as $code) {
            $options[$code] = self::label($code);
        }

        return $options;
    }

    public static function isRtl(?string $locale = null): bool
    {
        return self::canonicalize($locale ?? App::getLocale()) === 'ar';
    }

    /**
     * Document direction for the active (or given) locale.
     */
    public static function dir(?string $locale = null): string
    {
        return self::isRtl($locale) ? 'rtl' : 'ltr';
    }

    public static function icu(string $locale): string
    {
        return match (self::canonicalize($locale)) {
            'fr' => 'fr_CA',
            'ar' => 'ar',
            default => 'en_CA',
        };
    }

    /**
     * Contact override → organization default → fallback.
     */
    public static function forDocument(?Contact $contact, ?Company $company): string
    {
        foreach ([$contact?->locale, $company?->locale] as $locale) {
            if (self::isSupported($locale)) {
                return $locale;
            }
        }

        return self::canonicalize((string) config('app.default_locale', 'en'));
    }

    public static function apply(string $locale): void
    {
        $locale = self::canonicalize($locale);

        // Carbon's en_CA overrides relative-time wording ("in 2 days" instead of
        // "2 days from now"), so English keeps Carbon's plain `en` like main does.
        // Arabic uses Carbon's plain `ar` (not a regional tag) for relative times.
        $carbon = match ($locale) {
            'en' => 'en',
            'ar' => 'ar',
            default => self::icu($locale),
        };

        App::setLocale($locale);
        Carbon::setLocale($carbon);
        CarbonImmutable::setLocale($carbon);
    }

    /**
     * Render a customer/vendor document in that contact's document language.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function forContactDocument(?Contact $contact, ?Company $company, Closure $callback): mixed
    {
        return self::using(self::forDocument($contact, $company), $callback);
    }

    /**
     * Render staff mail in the recipient's UI language when they have one.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function forRecipient(mixed $notifiable, Closure $callback, ?Company $company = null): mixed
    {
        $locale = null;
        if (is_object($notifiable) && isset($notifiable->locale) && self::isSupported((string) $notifiable->locale)) {
            $locale = (string) $notifiable->locale;
        } elseif ($notifiable instanceof Contact) {
            $locale = self::forDocument($notifiable, $company);
        } elseif ($company !== null) {
            $locale = self::forDocument(null, $company);
        }

        return self::using(self::canonicalize($locale), $callback);
    }

    /**
     * Run $callback with $locale active, then restore the previous locale.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(string $locale, Closure $callback): mixed
    {
        $previous = App::getLocale();

        self::apply($locale);

        try {
            return $callback();
        } finally {
            self::apply($previous);
        }
    }

    /**
     * A document date. English keeps each template's own format;
     * every other locale prints ISO 8601 so dates match across documents,
     * except a day-first format (the UK's 04/03/2026), which a French
     * reader takes the same way and so keeps.
     */
    public static function formatDate(?CarbonInterface $date, string $english = 'n/j/Y'): string
    {
        if ($date === null) {
            return '—';
        }

        $immutable = CarbonImmutable::parse($date);

        if (App::getLocale() === 'en' || str_starts_with($english, 'd') || str_starts_with($english, 'j')) {
            return $immutable->format($english);
        }

        return $immutable->format('Y-m-d');
    }

    /**
     * Staff-facing dates. Canadian and other English books keep ISO so saved
     * exports and tests stay stable. Saudi books, and every non-English
     * language, print the company's short date format.
     */
    public static function displayDate(mixed $value, ?Company $company = null): string
    {
        $date = self::asDate($value);

        if ($date === null) {
            return '—';
        }

        $company = self::company($company);
        $iso = $date->toDateString();

        if (App::getLocale() === 'en' && $company?->jurisdiction !== Country::SaudiArabia) {
            return $iso;
        }

        $format = $company?->jurisdiction->shortDateFormat() ?? 'd/m/Y';

        return $date->format($format);
    }

    /**
     * Umm al-Qura date for Saudi books. Other jurisdictions return null so
     * callers can print the Gregorian date alone.
     */
    public static function hijriDate(mixed $value, ?Company $company = null): ?string
    {
        $date = self::asDate($value);
        $company = self::company($company);

        if ($date === null || $company?->jurisdiction !== Country::SaudiArabia) {
            return null;
        }

        if (! class_exists(\IntlDateFormatter::class)) {
            return null;
        }

        $locale = App::getLocale() === 'ar'
            ? 'ar_SA@calendar=islamic-umalqura;numbers=latn'
            : 'en@calendar=islamic-umalqura;numbers=latn';

        $formatter = new \IntlDateFormatter(
            $locale,
            \IntlDateFormatter::LONG,
            \IntlDateFormatter::NONE,
            'UTC',
            \IntlDateFormatter::TRADITIONAL,
            'd MMMM y',
        );

        $formatted = $formatter->format($date);

        return is_string($formatted) && $formatted !== '' ? $formatted : null;
    }

    /**
     * Gregorian date, with the Hijri equivalent on Saudi books.
     */
    public static function documentDate(mixed $value, string $format, ?Company $company = null): string
    {
        $date = self::asDate($value);

        if ($date === null) {
            return '—';
        }

        return self::withHijri(self::formatDate($date, $format), $date, $company);
    }

    public static function withHijri(string $gregorian, mixed $value, ?Company $company = null): string
    {
        $hijri = self::hijriDate($value, $company);

        return $hijri === null ? $gregorian : $gregorian.' · '.$hijri;
    }

    private static function company(?Company $company): ?Company
    {
        if ($company instanceof Company) {
            return $company;
        }

        $bound = app()->bound('current_company') ? app('current_company') : null;

        return $bound instanceof Company ? $bound : null;
    }

    private static function asDate(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::parse($value);
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::parse($value);
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
            return CarbonImmutable::parse($value);
        }

        return null;
    }

    /**
     * Translate a stored name for display, passing it through unchanged when the
     * catalog has no string for it. A name such as "validation" or "auth" matches
     * one of Laravel's grouped translation files, where __() returns an array.
     */
    public static function name(?string $value): string
    {
        $value = (string) $value;
        $translated = __($value);

        return is_string($translated) ? $translated : $value;
    }

    /**
     * Display a stored journal memo. System memos stay English in the ledger
     * so imports and audits remain stable; the screen translates the known
     * patterns and leaves a user-written memo unchanged.
     */
    public static function memo(?string $value): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        $exact = self::name($value);
        if ($exact !== $value) {
            return $exact;
        }

        $patterns = [
            '/^Invoice (.+) — (.+)$/u' => fn (array $m) => __('Invoice :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Vendor credit (.+) — (.+)$/u' => fn (array $m) => __('Vendor credit :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Credit memo (.+) — (.+)$/u' => fn (array $m) => __('Credit memo :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Receipt (.+) — (.+)$/u' => fn (array $m) => __('Receipt :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Payment (.+) — (.+)$/u' => fn (array $m) => __('Payment :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Cheque (.+) — (.+)$/u' => fn (array $m) => __('Cheque :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Sales receipt (.+) — (.+)$/u' => fn (array $m) => __('Sales receipt :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Bill (.+) — (.+)$/u' => fn (array $m) => __('Bill :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Reimbursement (.+) — (.+)$/u' => fn (array $m) => __('Reimbursement :no — :name', ['no' => $m[1], 'name' => $m[2]]),
            '/^Expense(?: (.+))? — (.+)$/u' => fn (array $m) => filled($m[1] ?? null)
                ? __('Expense :ref — :name', ['ref' => $m[1], 'name' => $m[2]])
                : __('Expense').' — '.$m[2],
            '/^Stock adjustment (.+) — (.+)$/u' => fn (array $m) => __('Stock adjustment :no — :reason', ['no' => $m[1], 'reason' => self::name($m[2])]),
            '/^Transfer (.+)$/u' => fn (array $m) => __('Transfer :no', ['no' => $m[1]]),
            '/^Deposit (.+)$/u' => fn (array $m) => __('Deposit :no', ['no' => $m[1]]),
            '/^Payroll payment (\d{4}-\d{2}-\d{2}) to (\d{4}-\d{2}-\d{2})$/u' => fn (array $m) => __('Payroll payment :start to :end', ['start' => self::displayDate($m[1]), 'end' => self::displayDate($m[2])]),
            '/^Payroll (\d{4}-\d{2}-\d{2}) to (\d{4}-\d{2}-\d{2})$/u' => fn (array $m) => __('Payroll :start to :end', ['start' => self::displayDate($m[1]), 'end' => self::displayDate($m[2])]),
            '/^Void of invoice (.+)$/u' => fn (array $m) => __('Void of invoice :no', ['no' => $m[1]]),
            '/^Void of vendor credit (.+)$/u' => fn (array $m) => __('Void of vendor credit :no', ['no' => $m[1]]),
            '/^Void of credit memo (.+)$/u' => fn (array $m) => __('Void of credit memo :no', ['no' => $m[1]]),
            '/^Void of receipt (.+)$/u' => fn (array $m) => __('Void of receipt :no', ['no' => $m[1]]),
            '/^Void of payment (.+)$/u' => fn (array $m) => __('Void of payment :no', ['no' => $m[1]]),
            '/^Void of deposit (.+)$/u' => fn (array $m) => __('Void of deposit :no', ['no' => $m[1]]),
            '/^Void of cheque (.+)$/u' => fn (array $m) => __('Void of cheque :no', ['no' => $m[1]]),
            '/^Void of sales receipt (.+)$/u' => fn (array $m) => __('Void of sales receipt :no', ['no' => $m[1]]),
            '/^Void of stock adjustment (.+)$/u' => fn (array $m) => __('Void of stock adjustment :no', ['no' => $m[1]]),
            '/^Void of adjustment (.+)$/u' => fn (array $m) => __('Void of adjustment :no', ['no' => $m[1]]),
            '/^Void of transfer (.+)$/u' => fn (array $m) => __('Void of transfer :no', ['no' => $m[1]]),
            '/^Void of expense (.+)$/u' => fn (array $m) => __('Void of expense :ref', ['ref' => $m[1]]),
            '/^Void of tax return payment (.+)$/u' => fn (array $m) => __('Void of tax return payment :no', ['no' => $m[1]]),
            '/^Void of payroll (.+)$/u' => fn (array $m) => __('Void of payroll :id', ['id' => $m[1]]),
            '/^Void of (.+)$/u' => fn (array $m) => __('Void of :document', ['document' => self::memo($m[1])]),
            '/^Reversal of (.+)$/u' => fn (array $m) => __('Reversal of :no', ['no' => $m[1]]),
            '/^AR — (.+)$/u' => fn (array $m) => __('AR — :name', ['name' => $m[1]]),
            '/^AP — (.+)$/u' => fn (array $m) => __('AP — :name', ['name' => $m[1]]),
            '/^(Bill|Expense) — (.+)$/u' => fn (array $m) => self::name($m[1]).' — '.$m[2],
            '/^Tax remittance — (.+)$/u' => fn (array $m) => __('Tax remittance — :no', ['no' => $m[1]]),
            '/^Tax refund — (.+)$/u' => fn (array $m) => __('Tax refund — :no', ['no' => $m[1]]),
            '/^Opening balance target: (.+)$/u' => fn (array $m) => __('Opening balance target: :account', ['account' => $m[1]]),
        ];

        foreach ($patterns as $pattern => $translate) {
            if (preg_match($pattern, $value, $matches) === 1) {
                return $translate($matches);
            }
        }

        return $value;
    }

    public static function formatMoney(int $cents, string $currency): string
    {
        return Money::fromCents($cents, $currency)->format();
    }
}
