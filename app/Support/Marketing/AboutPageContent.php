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
            'ceo_photo_alt',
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
                    'ar' => 'من نحن | mezan',
                    'en' => 'About us | mezan',
                ],
                'description' => [
                    'ar' => 'تعرّف على mezan: رسالتنا، رؤيتنا، وكلمة الرئيس التنفيذي حول بناء منصة المحاسبة السحابية للمنشآت في السعودية.',
                    'en' => 'Meet mezan: our mission, vision, and a word from our CEO on building cloud accounting for businesses in Saudi Arabia.',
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
