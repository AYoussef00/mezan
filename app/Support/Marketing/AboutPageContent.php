<?php

namespace App\Support\Marketing;

use App\Support\Seo\SeoAuditor;
use App\Support\SiteSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Editable public About page copy and team. Defaults come from the language
 * files and marketing config until a site admin saves an override.
 */
final class AboutPageContent
{
    public const SETTING_KEY = 'marketing_about';

    /**
     * @return list<string>
     */
    public static function copyKeys(): array
    {
        return [
            'eyebrow',
            'h1',
            'lede',
            'meet_team',
            'snapshot_eyebrow',
            'snapshot_title',
            'snapshot_body',
            'stat_market_label',
            'stat_market_value',
            'stat_base_label',
            'stat_base_value',
            'stat_product_label',
            'stat_product_value',
            'stat_focus_label',
            'stat_focus_value',
            'story_eyebrow',
            'story_title',
            'story_p1',
            'story_p2',
            'mission_title',
            'mission_body',
            'vision_title',
            'vision_body',
            'values_eyebrow',
            'values_title',
            'values_lede',
            'value_clarity_title',
            'value_clarity_body',
            'value_trust_title',
            'value_trust_body',
            'value_local_title',
            'value_local_body',
            'value_care_title',
            'value_care_body',
            'team_eyebrow',
            'team_title',
            'team_lede',
            'team_count',
            'team_photo_alt',
            'work_eyebrow',
            'work_title',
            'work_body',
            'work_point_1',
            'work_point_2',
            'work_point_3',
            'contact_title',
            'contact_body',
            'contact_eyebrow',
            'contact_address',
            'contact_hours',
        ];
    }

    /**
     * @return array{
     *     seo: array{title: array{ar: string, en: string}, description: array{ar: string, en: string}},
     *     copy: array<string, array{ar: string, en: string}>,
     *     contact: array{email: string, phone: string},
     *     team: list<array{id: string, photo: string, name: array{ar: string, en: string}, role: array{ar: string, en: string}, focus: array{ar: string, en: string}}>
     * }
     */
    public static function get(): array
    {
        $saved = SiteSettings::get(self::SETTING_KEY);

        return self::merge(self::defaults(), is_array($saved) ? $saved : []);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function save(array $payload): void
    {
        SiteSettings::set(self::SETTING_KEY, self::merge(self::defaults(), $payload));
        Cache::forget(SeoAuditor::CACHE_KEY);
    }

    /**
     * Flattened copy for the current (or given) locale.
     *
     * @return array<string, string>
     */
    public static function copy(?string $locale = null): array
    {
        $locale = self::locale($locale);
        $content = self::get();
        $flat = [];

        foreach ($content['copy'] as $key => $values) {
            $flat[$key] = (string) ($values[$locale] ?: $values['ar']);
        }

        $flat['contact_email'] = $content['contact']['email'];
        $flat['contact_phone'] = $content['contact']['phone'];

        return $flat;
    }

    /**
     * @return list<array{id: string, photo: string, name: string, role: string, focus: string, photo_url: string}>
     */
    public static function team(?string $locale = null): array
    {
        $locale = self::locale($locale);
        $members = [];

        foreach (self::get()['team'] as $member) {
            $name = (string) (($member['name'][$locale] ?? '') ?: ($member['name']['ar'] ?? ''));
            if ($name === '') {
                continue;
            }

            $members[] = [
                'id' => (string) $member['id'],
                'photo' => (string) $member['photo'],
                'photo_url' => self::photoUrl((string) $member['photo']),
                'name' => $name,
                'role' => (string) (($member['role'][$locale] ?? '') ?: ($member['role']['ar'] ?? '')),
                'focus' => (string) (($member['focus'][$locale] ?? '') ?: ($member['focus']['ar'] ?? '')),
            ];
        }

        return $members;
    }

    /**
     * @return array{title: string, description: string, h1: string}
     */
    public static function seo(?string $locale = null): array
    {
        $locale = self::locale($locale);
        $content = self::get();

        return [
            'title' => (string) ($content['seo']['title'][$locale] ?: $content['seo']['title']['ar']),
            'description' => (string) ($content['seo']['description'][$locale] ?: $content['seo']['description']['ar']),
            'h1' => (string) ($content['copy']['h1'][$locale] ?: $content['copy']['h1']['ar']),
        ];
    }

    public static function photoUrl(string $photo): string
    {
        if ($photo === '') {
            return asset('logo/mezan-wordmark-v4.png');
        }

        if (str_starts_with($photo, 'http://') || str_starts_with($photo, 'https://') || str_starts_with($photo, '/')) {
            return $photo;
        }

        return asset($photo);
    }

    public static function isUploadedPhoto(string $photo): bool
    {
        return str_starts_with($photo, 'marketing/team/upload-');
    }

    /**
     * @return array{
     *     seo: array{title: array{ar: string, en: string}, description: array{ar: string, en: string}},
     *     copy: array<string, array{ar: string, en: string}>,
     *     contact: array{email: string, phone: string},
     *     team: list<array{id: string, photo: string, name: array{ar: string, en: string}, role: array{ar: string, en: string}, focus: array{ar: string, en: string}}>
     * }
     */
    public static function defaults(): array
    {
        $copy = [];

        foreach (self::copyKeys() as $key) {
            $copy[$key] = [
                'ar' => self::defaultCopy($key, 'ar'),
                'en' => self::defaultCopy($key, 'en'),
            ];
        }

        $team = [];
        foreach (config('marketing.team', []) as $index => $member) {
            if (! is_array($member)) {
                continue;
            }

            $team[] = [
                'id' => 'seed-'.$index,
                'photo' => (string) ($member['photo'] ?? ''),
                'name' => [
                    'ar' => (string) ($member['name']['ar'] ?? ''),
                    'en' => (string) ($member['name']['en'] ?? ''),
                ],
                'role' => [
                    'ar' => (string) ($member['role']['ar'] ?? ''),
                    'en' => (string) ($member['role']['en'] ?? ''),
                ],
                'focus' => [
                    'ar' => (string) ($member['focus']['ar'] ?? ''),
                    'en' => (string) ($member['focus']['en'] ?? ''),
                ],
            ];
        }

        return [
            'seo' => [
                'title' => [
                    'ar' => 'من نحن | mezan',
                    'en' => 'About us | mezan',
                ],
                'description' => [
                    'ar' => 'تعرّف على mezan وفريق العمل: رسالتنا، قيمنا، والأشخاص اللي يبنون نظام المحاسبة السحابي للمنشآت في السعودية.',
                    'en' => 'Meet mezan and the team: our mission, values, and the people building cloud accounting for businesses in Saudi Arabia.',
                ],
            ],
            'copy' => $copy,
            'contact' => [
                'email' => (string) config('seo.contact_email'),
                'phone' => (string) config('seo.contact_phone'),
            ],
            'team' => $team,
        ];
    }

    public static function newMemberId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $saved
     * @return array{
     *     seo: array{title: array{ar: string, en: string}, description: array{ar: string, en: string}},
     *     copy: array<string, array{ar: string, en: string}>,
     *     contact: array{email: string, phone: string},
     *     team: list<array{id: string, photo: string, name: array{ar: string, en: string}, role: array{ar: string, en: string}, focus: array{ar: string, en: string}}>
     * }
     */
    private static function merge(array $defaults, array $saved): array
    {
        $merged = $defaults;

        foreach (['title', 'description'] as $seoKey) {
            foreach (['ar', 'en'] as $locale) {
                $value = $saved['seo'][$seoKey][$locale] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $merged['seo'][$seoKey][$locale] = $value;
                }
            }
        }

        foreach (self::copyKeys() as $key) {
            foreach (['ar', 'en'] as $locale) {
                $value = $saved['copy'][$key][$locale] ?? null;
                if (is_string($value)) {
                    $merged['copy'][$key][$locale] = $value;
                }
            }
        }

        foreach (['email', 'phone'] as $contactKey) {
            $value = $saved['contact'][$contactKey] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $merged['contact'][$contactKey] = $value;
            }
        }

        if (isset($saved['team']) && is_array($saved['team'])) {
            $team = [];
            foreach ($saved['team'] as $member) {
                if (! is_array($member)) {
                    continue;
                }

                $team[] = [
                    'id' => is_string($member['id'] ?? null) && $member['id'] !== '' ? $member['id'] : self::newMemberId(),
                    'photo' => is_string($member['photo'] ?? null) ? $member['photo'] : '',
                    'name' => [
                        'ar' => (string) ($member['name']['ar'] ?? ''),
                        'en' => (string) ($member['name']['en'] ?? ''),
                    ],
                    'role' => [
                        'ar' => (string) ($member['role']['ar'] ?? ''),
                        'en' => (string) ($member['role']['en'] ?? ''),
                    ],
                    'focus' => [
                        'ar' => (string) ($member['focus']['ar'] ?? ''),
                        'en' => (string) ($member['focus']['en'] ?? ''),
                    ],
                ];
            }
            $merged['team'] = $team;
        }

        return $merged;
    }

    private static function defaultCopy(string $key, string $locale): string
    {
        $map = [
            'contact_eyebrow' => 'marketing.contact.eyebrow',
            'contact_address' => 'marketing.contact.address',
            'contact_hours' => 'marketing.contact.hours',
        ];

        return (string) trans($map[$key] ?? 'marketing.about.'.$key, [], $locale);
    }

    private static function locale(?string $locale): string
    {
        $locale ??= app()->getLocale();

        return $locale === 'en' ? 'en' : 'ar';
    }
}
