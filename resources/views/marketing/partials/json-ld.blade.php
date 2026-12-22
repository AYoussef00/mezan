@php
    use App\Support\Http\CanonicalUrl;
    use App\Support\Seo\MarketingPageCatalog;

    $homeUrl = CanonicalUrl::route('home');
    $canonical = $canonical ?? $homeUrl;
    $title = $seo['title'] ?? config('seo.default_title');
    $description = $seo['description'] ?? config('seo.default_description');
    $siteName = (string) config('seo.site_name');
    $siteNameEn = (string) config('seo.site_name_en');
    $email = (string) config('seo.contact_email');
    $phone = (string) config('seo.contact_phone');
    $orgId = $homeUrl.'#organization';
    $websiteId = $homeUrl.'#website';
    $appId = $homeUrl.'#software';

    $organization = [
        '@type' => 'Organization',
        '@id' => $orgId,
        'name' => $siteName,
        'alternateName' => $siteNameEn,
        'url' => $homeUrl,
        'logo' => CanonicalUrl::to('/logo/mezan-wordmark-v4.png'),
        'email' => $email,
        'telephone' => $phone,
        'address' => [
            '@type' => 'PostalAddress',
            'addressLocality' => (string) config('seo.contact_locality'),
            'addressCountry' => (string) config('seo.contact_country'),
        ],
    ];

    $inLanguage = app()->getLocale() === 'en' ? 'en' : 'ar-SA';

    $website = [
        '@type' => 'WebSite',
        '@id' => $websiteId,
        'url' => $homeUrl,
        'name' => $siteName,
        'alternateName' => $siteNameEn,
        'inLanguage' => $inLanguage,
        'publisher' => ['@id' => $orgId],
    ];

    $software = [
        '@type' => 'SoftwareApplication',
        '@id' => $appId,
        'name' => $siteName,
        'alternateName' => $siteNameEn,
        'applicationCategory' => 'BusinessApplication',
        'applicationSubCategory' => 'AccountingSoftware',
        'operatingSystem' => 'Web',
        'url' => $homeUrl,
        'description' => (string) config('seo.default_description'),
        'inLanguage' => ['ar-SA', 'en'],
        'areaServed' => 'SA',
        'screenshot' => CanonicalUrl::to('/marketing/screenshots/live/ar/dashboard.jpg'),
        'offers' => [
            '@type' => 'Offer',
            'price' => '0',
            'priceCurrency' => 'SAR',
            'description' => '14-day free trial without credit card',
        ],
        'featureList' => [
            'المحاسبة السحابية والقيود الآلية',
            'الفوترة الإلكترونية ومتابعة المستحقات',
            'ضريبة القيمة المضافة وإقراراتها',
            'نقاط البيع والمخزون والمستودعات',
            'الموارد البشرية والرواتب',
            'تعدد الشركات والفروع والتقارير المالية الفورية',
        ],
        'provider' => ['@id' => $orgId],
    ];

    $webPage = [
        '@type' => ($seo['slug'] ?? '') === 'about' ? 'AboutPage' : 'WebPage',
        '@id' => $canonical.'#webpage',
        'url' => $canonical,
        'name' => $title,
        'description' => $description,
        'inLanguage' => $inLanguage,
        'isPartOf' => ['@id' => $websiteId],
        'about' => ['@id' => ($seo['slug'] ?? '') === 'about' ? $orgId : $appId],
        'publisher' => ['@id' => $orgId],
    ];

    $graph = [$organization, $website, $software, $webPage];

    if (! empty($faqItems) && is_array($faqItems)) {
        $graph[] = [
            '@type' => 'FAQPage',
            '@id' => $canonical.'#faq',
            'mainEntity' => array_map(static fn (array $item) => [
                '@type' => 'Question',
                'name' => $item['q'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $item['a'],
                ],
            ], $faqItems),
            'isPartOf' => ['@id' => $canonical.'#webpage'],
        ];
    }

    $payload = [
        '@context' => 'https://schema.org',
        '@graph' => $graph,
    ];
@endphp
<script type="application/ld+json">{!! json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
