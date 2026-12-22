<?php

namespace App\Support\Marketing;

/**
 * Paid-ads landing pages (`/campaigns/{slug}`) and the answers their lead
 * forms accept. Stored values are stable keys; labels come from
 * `lang/{locale}/campaigns.php` so the admin list follows the UI locale.
 */
final class CampaignCatalog
{
    /** @var array<string, array{activities: list<string>, sizes: list<string>}> */
    private const CAMPAIGNS = [
        'pos' => [
            'activities' => ['cafe', 'restaurant', 'retail', 'grocery', 'bakery', 'services', 'other'],
            'sizes' => ['1', '2_3', '4_10', '10_plus'],
        ],
    ];

    /** @var list<string> */
    public const BUSINESS_STATUSES = ['cr', 'freelance', 'planning'];

    /**
     * Dial code and the national number pattern (without the leading zero).
     *
     * @var array<string, array{dial: string, pattern: string}>
     */
    public const PHONE_COUNTRIES = [
        'SA' => ['dial' => '966', 'pattern' => '/^5\d{8}$/'],
        'AE' => ['dial' => '971', 'pattern' => '/^5\d{8}$/'],
        'KW' => ['dial' => '965', 'pattern' => '/^[569]\d{7}$/'],
        'QA' => ['dial' => '974', 'pattern' => '/^[3567]\d{7}$/'],
        'BH' => ['dial' => '973', 'pattern' => '/^[36]\d{7}$/'],
        'OM' => ['dial' => '968', 'pattern' => '/^[79]\d{7}$/'],
    ];

    /**
     * Query parameters copied from the ad click onto the lead.
     *
     * @var list<string>
     */
    public const ATTRIBUTION_KEYS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'gclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid', 'landing', 'referrer',
    ];

    public static function exists(string $slug): bool
    {
        return isset(self::CAMPAIGNS[$slug]);
    }

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_keys(self::CAMPAIGNS);
    }

    /**
     * @return list<string>
     */
    public static function activities(string $slug): array
    {
        return self::CAMPAIGNS[$slug]['activities'] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function sizes(string $slug): array
    {
        return self::CAMPAIGNS[$slug]['sizes'] ?? [];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function labels(string $slug, string $group, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn (string $key) => [$key => __("campaigns.{$slug}.options.{$group}.{$key}")])->all();
    }

    /**
     * National number without spaces, dashes or the trunk zero.
     */
    public static function nationalNumber(string $phone): string
    {
        return ltrim(preg_replace('/\D+/', '', $phone) ?? '', '0');
    }

    public static function e164(string $country, string $phone): string
    {
        return '+'.self::PHONE_COUNTRIES[$country]['dial'].self::nationalNumber($phone);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return list<string>
     */
    public static function describe(string $slug, ?string $activity, array $details): array
    {
        $line = [];
        if ($activity !== null && in_array($activity, self::activities($slug), true)) {
            $line[] = __("campaigns.{$slug}.options.activities.{$activity}");
        }
        if (in_array($details['size'] ?? null, self::sizes($slug), true)) {
            $line[] = __("campaigns.{$slug}.options.sizes.{$details['size']}");
        }
        if (in_array($details['business_status'] ?? null, self::BUSINESS_STATUSES, true)) {
            $line[] = __("campaigns.{$slug}.options.business_statuses.{$details['business_status']}");
        }

        return $line;
    }
}
