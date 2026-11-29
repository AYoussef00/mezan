<?php

namespace App\Support\Seo;

use App\Support\Http\CanonicalUrl;

/**
 * Canonical public marketing pages for sitemap, metadata, and routes.
 * Only include pages that ship real Blade content and verified product capabilities.
 */
final class MarketingPageCatalog
{
    /**
     * @return list<array{
     *     slug: string,
     *     route: string,
     *     path: string,
     *     title: string,
     *     description: string,
     *     h1: string,
     *     og_type: string,
     *     changefreq: string,
     *     priority: string
     * }>
     */
    public static function all(): array
    {
        return [
            [
                'slug' => 'home',
                'route' => 'home',
                'path' => '/',
                'title' => (string) config('seo.default_title'),
                'description' => (string) config('seo.default_description'),
                'h1' => 'تعرف على وضع منشأتك.. قبل ما تتخذ قرارك.',
                'og_type' => 'website',
                'changefreq' => 'weekly',
                'priority' => '1.0',
            ],
            [
                'slug' => 'accounting-software',
                'route' => 'marketing.accounting-software',
                'path' => '/accounting-software',
                'title' => 'برنامج محاسبة للشركات والمنشآت في السعودية | ميزان',
                'description' => 'تعرّف على ميزان كنظام محاسبي يساعد المنشآت في السعودية على تنظيم الحسابات والفواتير والعمليات المالية ومتابعة التقارير من منصة سحابية واحدة.',
                'h1' => 'نظام محاسبي يساعدك تدير منشأتك وتفهم أرقامك بوضوح.',
                'og_type' => 'website',
                'changefreq' => 'monthly',
                'priority' => '0.9',
            ],
            [
                'slug' => 'invoicing',
                'route' => 'marketing.invoicing',
                'path' => '/invoicing',
                'title' => 'إدارة الفواتير والمستحقات | ميزان',
                'description' => 'أنشئ فواتير البيع، وتابع المدفوع والمتبقي، واعرف المستحقات ومواعيد متابعتها من خلال أدوات الفوترة في ميزان.',
                'h1' => 'فواتيرك ومستحقاتك تحت المتابعة.',
                'og_type' => 'website',
                'changefreq' => 'monthly',
                'priority' => '0.8',
            ],
            [
                'slug' => 'financial-reports',
                'route' => 'marketing.financial-reports',
                'path' => '/financial-reports',
                'title' => 'التقارير المالية وإدارة الأداء | ميزان',
                'description' => 'استعرض التقارير المالية الأساسية، وقارن الإيرادات بالمصروفات، وتابع الأرباح والتدفقات النقدية وأعمار الديون في ميزان.',
                'h1' => 'لا تكتفي بمعرفة الأرقام، افهم وش تعني.',
                'og_type' => 'website',
                'changefreq' => 'monthly',
                'priority' => '0.8',
            ],
            [
                'slug' => 'sales-and-purchases',
                'route' => 'marketing.sales-and-purchases',
                'path' => '/sales-and-purchases',
                'title' => 'إدارة المبيعات والمشتريات | ميزان',
                'description' => 'نظّم عمليات البيع والشراء، وتابع فواتير العملاء والموردين، واعرف المبالغ المحصلة والمستحقة في ميزان.',
                'h1' => 'من حركة البيع والشراء إلى متابعة الالتزامات.',
                'og_type' => 'website',
                'changefreq' => 'monthly',
                'priority' => '0.8',
            ],
            [
                'slug' => 'vat-management',
                'route' => 'marketing.vat-management',
                'path' => '/vat-management',
                'title' => 'متابعة ضريبة القيمة المضافة في سجلاتك | ميزان',
                'description' => 'تابع ضريبة القيمة المضافة على المبيعات والمشتريات، وراجع ضريبة المدخلات والمخرجات ضمن سجلاتك المالية في ميزان.',
                'h1' => 'بياناتك الضريبية في مكان واحد.',
                'og_type' => 'website',
                'changefreq' => 'monthly',
                'priority' => '0.7',
            ],
            [
                'slug' => 'multi-company-accounting',
                'route' => 'marketing.multi-company-accounting',
                'path' => '/multi-company-accounting',
                'title' => 'إدارة حسابات الشركات والمنشآت المتعددة | ميزان',
                'description' => 'تابع حسابات شركاتك ومنشآتك وفروعك من خلال بيئة عمل موحدة في ميزان، بدون تشتت بين أنظمة متعددة.',
                'h1' => 'تابع أكثر من منشأة من بيئة عمل واحدة.',
                'og_type' => 'website',
                'changefreq' => 'monthly',
                'priority' => '0.7',
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findBySlug(string $slug): ?array
    {
        foreach (self::all() as $page) {
            if ($page['slug'] === $slug) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Absolute canonical URL for a catalog entry (no query string).
     *
     * @param  array<string, mixed>  $page
     */
    public static function canonicalUrl(array $page): string
    {
        if (($page['route'] ?? '') === 'home') {
            return CanonicalUrl::route('home');
        }

        return CanonicalUrl::route((string) $page['route']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function sitemapEntries(): array
    {
        return self::all();
    }
}
