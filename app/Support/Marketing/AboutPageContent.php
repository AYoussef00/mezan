<?php

namespace App\Support\Marketing;

use App\Support\Seo\SeoAuditor;
use App\Support\SiteSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Editable public About page copy, CEO message, and uploaded photos.
 * Defaults come from the language files and marketing config until a site admin saves an override.
 */
final class AboutPageContent
{
    public const SETTING_KEY = 'marketing_about_v2';

    /**
     * Earlier saves stored copy for a different page layout; only the CEO,
     * contact, and media values carry over from it.
     */
    public const LEGACY_SETTING_KEY = 'marketing_about';

    /**
     * @return list<string>
     */
    public static function copyKeys(): array
    {
        return [
            'eyebrow',
            'h1',
            'lede',
            'hero_primary',
            'hero_secondary',
            'hero_statement_title',
            'hero_statement_body',
            'who_eyebrow',
            'who_title',
            'who_body_1',
            'who_body_2',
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
            'story_p3',
            'mission_eyebrow',
            'mission_title',
            'mission_body',
            'vision_eyebrow',
            'vision_title',
            'vision_body',
            'philosophy_eyebrow',
            'philosophy_title',
            'philosophy_lede',
            'philosophy_1_title',
            'philosophy_1_body',
            'philosophy_2_title',
            'philosophy_2_body',
            'philosophy_3_title',
            'philosophy_3_body',
            'values_eyebrow',
            'values_title',
            'values_lede',
            'value_1_title',
            'value_1_body',
            'value_2_title',
            'value_2_body',
            'value_3_title',
            'value_3_body',
            'value_4_title',
            'value_4_body',
            'ceo_photo_alt',
            'commitment_eyebrow',
            'commitment_title',
            'commitment_lede',
            'commitment_1_title',
            'commitment_1_body',
            'commitment_2_title',
            'commitment_2_body',
            'commitment_3_title',
            'commitment_3_body',
            'commitment_4_title',
            'commitment_4_body',
            'closing_title',
            'closing_body',
            'closing_primary',
            'closing_secondary',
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
     *     ceo: array{
     *         photo: string,
     *         name: array{ar: string, en: string},
     *         role: array{ar: string, en: string},
     *         eyebrow: array{ar: string, en: string},
     *         headline: array{ar: string, en: string},
     *         message: array{ar: string, en: string}
     *     },
     *     media: array{hero_photo: string}
     * }
     */
    public static function get(): array
    {
        $saved = SiteSettings::get(self::SETTING_KEY);

        if (! is_array($saved)) {
            $legacy = SiteSettings::get(self::LEGACY_SETTING_KEY);
            $saved = is_array($legacy)
                ? array_intersect_key($legacy, array_flip(['ceo', 'contact', 'media']))
                : [];
        }

        return self::merge(self::defaults(), $saved);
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
     * @return array{photo: string, photo_url: string, name: string, role: string, eyebrow: string, headline: string, message: string, paragraphs: list<string>}
     */
    public static function ceo(?string $locale = null): array
    {
        $locale = self::locale($locale);
        $ceo = self::get()['ceo'];

        $message = (string) (($ceo['message'][$locale] ?? '') ?: ($ceo['message']['ar'] ?? ''));
        $paragraphs = array_values(array_filter(
            array_map('trim', preg_split('/\R{2,}/', $message) ?: []),
            fn (string $p): bool => $p !== '',
        ));

        return [
            'photo' => (string) $ceo['photo'],
            'photo_url' => self::photoUrl((string) $ceo['photo']),
            'name' => (string) (($ceo['name'][$locale] ?? '') ?: ($ceo['name']['ar'] ?? '')),
            'role' => (string) (($ceo['role'][$locale] ?? '') ?: ($ceo['role']['ar'] ?? '')),
            'eyebrow' => (string) (($ceo['eyebrow'][$locale] ?? '') ?: ($ceo['eyebrow']['ar'] ?? '')),
            'headline' => (string) (($ceo['headline'][$locale] ?? '') ?: ($ceo['headline']['ar'] ?? '')),
            'message' => $message,
            'paragraphs' => $paragraphs,
        ];
    }

    /**
     * @return array{hero_photo: string, hero_photo_url: string}
     */
    public static function media(): array
    {
        $heroPhoto = (string) (self::get()['media']['hero_photo'] ?? '');

        return [
            'hero_photo' => $heroPhoto,
            'hero_photo_url' => $heroPhoto !== '' ? self::photoUrl($heroPhoto) : '',
        ];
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
        return str_starts_with($photo, 'marketing/about/upload-')
            || str_starts_with($photo, 'marketing/team/upload-');
    }

    /**
     * @return array{
     *     seo: array{title: array{ar: string, en: string}, description: array{ar: string, en: string}},
     *     copy: array<string, array{ar: string, en: string}>,
     *     contact: array{email: string, phone: string},
     *     ceo: array{
     *         photo: string,
     *         name: array{ar: string, en: string},
     *         role: array{ar: string, en: string},
     *         eyebrow: array{ar: string, en: string},
     *         headline: array{ar: string, en: string},
     *         message: array{ar: string, en: string}
     *     },
     *     media: array{hero_photo: string}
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

        $firstMember = config('marketing.team.0', []);
        $ceoPhoto = is_array($firstMember) ? (string) ($firstMember['photo'] ?? '') : '';
        $ceoNameAr = is_array($firstMember) ? (string) ($firstMember['name']['ar'] ?? 'فيصل الحربي') : 'فيصل الحربي';
        $ceoNameEn = is_array($firstMember) ? (string) ($firstMember['name']['en'] ?? 'Faisal Al-Harbi') : 'Faisal Al-Harbi';
        $ceoRoleAr = is_array($firstMember) ? (string) ($firstMember['role']['ar'] ?? 'الرئيس التنفيذي') : 'الرئيس التنفيذي';
        $ceoRoleEn = is_array($firstMember) ? (string) ($firstMember['role']['en'] ?? 'Chief Executive Officer') : 'Chief Executive Officer';

        return [
            'seo' => [
                'title' => [
                    'ar' => (string) trans('marketing.about.seo_title', [], 'ar'),
                    'en' => (string) trans('marketing.about.seo_title', [], 'en'),
                ],
                'description' => [
                    'ar' => (string) trans('marketing.about.seo_description', [], 'ar'),
                    'en' => (string) trans('marketing.about.seo_description', [], 'en'),
                ],
            ],
            'copy' => $copy,
            'contact' => [
                'email' => (string) config('seo.contact_email'),
                'phone' => (string) config('seo.contact_phone'),
            ],
            'ceo' => [
                'photo' => $ceoPhoto,
                'name' => ['ar' => $ceoNameAr, 'en' => $ceoNameEn],
                'role' => ['ar' => $ceoRoleAr, 'en' => $ceoRoleEn],
                'eyebrow' => [
                    'ar' => (string) trans('marketing.about.ceo_eyebrow', [], 'ar'),
                    'en' => (string) trans('marketing.about.ceo_eyebrow', [], 'en'),
                ],
                'headline' => [
                    'ar' => (string) trans('marketing.about.ceo_headline', [], 'ar'),
                    'en' => (string) trans('marketing.about.ceo_headline', [], 'en'),
                ],
                'message' => [
                    'ar' => (string) trans('marketing.about.ceo_message', [], 'ar'),
                    'en' => (string) trans('marketing.about.ceo_message', [], 'en'),
                ],
            ],
            'media' => [
                'hero_photo' => '',
            ],
        ];
    }

    public static function newUploadId(): string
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
     *     ceo: array{
     *         photo: string,
     *         name: array{ar: string, en: string},
     *         role: array{ar: string, en: string},
     *         eyebrow: array{ar: string, en: string},
     *         headline: array{ar: string, en: string},
     *         message: array{ar: string, en: string}
     *     },
     *     media: array{hero_photo: string}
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

        if (isset($saved['ceo']) && is_array($saved['ceo'])) {
            if (is_string($saved['ceo']['photo'] ?? null)) {
                $merged['ceo']['photo'] = $saved['ceo']['photo'];
            }

            foreach (['name', 'role', 'eyebrow', 'headline', 'message'] as $field) {
                foreach (['ar', 'en'] as $locale) {
                    $value = $saved['ceo'][$field][$locale] ?? null;
                    if (is_string($value)) {
                        $merged['ceo'][$field][$locale] = $value;
                    }
                }
            }
        }

        if (isset($saved['media']) && is_array($saved['media']) && is_string($saved['media']['hero_photo'] ?? null)) {
            $merged['media']['hero_photo'] = $saved['media']['hero_photo'];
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
