<?php

namespace App\Support\Marketing;

use App\Support\SiteSettings;
use Illuminate\Support\Carbon;

/**
 * Site-admin-managed copy shared by the campaign landing pages: a limited-time
 * offer, a review rating, headline figures and customer testimonials.
 *
 * Nothing here has a default. Every block stays hidden until the admin enters
 * real values, so an ad never shows an invented rating or quote.
 */
final class CampaignContent
{
    public const SETTING_KEY = 'marketing.campaign_content';

    public const MAX_STATS = 3;

    public const MAX_TESTIMONIALS = 9;

    private const TIMEZONE = 'Asia/Riyadh';

    /**
     * @return array{offer: array<string, mixed>, rating: array<string, mixed>, stats: list<array<string, string>>, testimonials: list<array<string, string>>}
     */
    public static function raw(): array
    {
        $stored = SiteSettings::get(self::SETTING_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        $blank = ['badge' => '', 'headline' => '', 'note' => ''];

        return [
            'offer' => array_replace(
                ['enabled' => false, 'ends_on' => '', 'ar' => $blank, 'en' => $blank],
                is_array($stored['offer'] ?? null) ? $stored['offer'] : [],
            ),
            'rating' => array_replace(['score' => '', 'count' => '', 'source' => ''], is_array($stored['rating'] ?? null) ? $stored['rating'] : []),
            'stats' => array_values(array_filter($stored['stats'] ?? [], 'is_array')),
            'testimonials' => array_values(array_filter($stored['testimonials'] ?? [], 'is_array')),
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     */
    public static function save(array $content): void
    {
        SiteSettings::set(self::SETTING_KEY, $content);
    }

    /**
     * The running offer in the given locale, or null when off, expired or empty.
     *
     * @return array{badge: string, headline: string, note: string, ends_at: Carbon|null}|null
     */
    public static function offer(string $locale): ?array
    {
        $offer = self::raw()['offer'];
        if (! ($offer['enabled'] ?? false)) {
            return null;
        }

        $endsAt = self::endOfDay((string) ($offer['ends_on'] ?? ''));
        if ($endsAt !== null && $endsAt->isPast()) {
            return null;
        }

        $copy = is_array($offer[$locale] ?? null) ? $offer[$locale] : [];
        if (trim((string) ($copy['headline'] ?? '')) === '') {
            return null;
        }

        return [
            'badge' => (string) ($copy['badge'] ?? ''),
            'headline' => (string) $copy['headline'],
            'note' => (string) ($copy['note'] ?? ''),
            'ends_at' => $endsAt,
        ];
    }

    /**
     * @return array{score: string, count: int|null, source: string}|null
     */
    public static function rating(): ?array
    {
        $rating = self::raw()['rating'];
        $score = (float) ($rating['score'] ?? 0);
        if ($score <= 0 || $score > 5) {
            return null;
        }

        $count = (int) ($rating['count'] ?? 0);

        return [
            'score' => rtrim(rtrim(number_format($score, 1, '.', ''), '0'), '.'),
            'count' => $count > 0 ? $count : null,
            'source' => trim((string) ($rating['source'] ?? '')),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function stats(string $locale): array
    {
        return collect(self::raw()['stats'])
            ->map(fn (array $stat) => [
                'value' => trim((string) ($stat['value'] ?? '')),
                'label' => trim((string) ($stat[$locale] ?? '')),
            ])
            ->filter(fn (array $stat) => $stat['value'] !== '' && $stat['label'] !== '')
            ->take(self::MAX_STATS)
            ->values()
            ->all();
    }

    /**
     * Testimonials written in the visitor's language.
     *
     * @return list<array{name: string, role: string, quote: string}>
     */
    public static function testimonials(string $locale): array
    {
        return collect(self::raw()['testimonials'])
            ->filter(fn (array $t) => ($t['locale'] ?? 'ar') === $locale)
            ->map(fn (array $t) => [
                'name' => trim((string) ($t['name'] ?? '')),
                'role' => trim((string) ($t['role'] ?? '')),
                'quote' => trim((string) ($t['quote'] ?? '')),
            ])
            ->filter(fn (array $t) => $t['name'] !== '' && $t['quote'] !== '')
            ->take(self::MAX_TESTIMONIALS)
            ->values()
            ->all();
    }

    public static function endOfDay(string $date): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $date, self::TIMEZONE)->endOfDay();
    }
}
