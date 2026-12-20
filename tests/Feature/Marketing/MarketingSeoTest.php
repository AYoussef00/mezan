<?php

use App\Support\Http\CanonicalUrl;
use App\Support\Locales;
use App\Support\Seo\MarketingPageCatalog;

beforeEach(function () {
    $this->withCookie(Locales::COOKIE, 'ar');
    app()->setLocale('ar');
});

it('serves homepage with unique seo tags and json-ld', function () {
    $home = MarketingPageCatalog::findBySlug('home');

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('<link rel="canonical"', false)
        ->assertSee(e($home['title']), false)
        ->assertSee(e($home['description']), false)
        ->assertSee('application/ld+json', false)
        ->assertSee('"@type":"FAQPage"', false)
        ->assertSee('"@type":"SoftwareApplication"', false)
        ->assertSee('og:image', false)
        ->assertDontSee('fonts.googleapis.com', false);
});

it('serves robots.txt with an absolute sitemap directive', function () {
    $this->get(route('robots'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Sitemap: '.CanonicalUrl::route('sitemap'), false)
        ->assertSee('Disallow: /admin', false)
        ->assertSee('Allow: /about', false)
        ->assertSee('Allow: /accounting-software', false);
});

it('serves an xml sitemap of public marketing urls only', function () {
    $response = $this->get(route('sitemap'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    foreach (MarketingPageCatalog::sitemapEntries() as $entry) {
        $response->assertSee('<loc>'.MarketingPageCatalog::canonicalUrl($entry).'</loc>', false);
    }

    $response->assertDontSee('/login', false)
        ->assertDontSee('/admin', false)
        ->assertDontSee('/interest-requests', false);
});

it('serves landing pages with unique titles and a single h1', function (string $slug) {
    $page = MarketingPageCatalog::findBySlug($slug);

    $html = $this->get(route('marketing.'.$slug))
        ->assertOk()
        ->assertSee(e($page['title']), false)
        ->assertSee(e($page['description']), false)
        ->assertSee('<h1', false)
        ->assertSee(e($page['h1']), false)
        ->assertSee('rel="canonical"', false)
        ->getContent();

    expect(substr_count(strtolower($html), '<h1'))->toBe(1);
})->with([
    'about',
    'accounting-software',
    'invoicing',
    'financial-reports',
    'sales-and-purchases',
    'vat-management',
    'multi-company-accounting',
]);

it('serves the about page with the CEO message', function () {
    $this->get(route('marketing.about'))
        ->assertOk()
        ->assertSee('<title>من نحن | mezan منصة محاسبة سحابية سعودية</title>', false)
        ->assertSee('فيصل الحربي', false)
        ->assertSee('الرئيس التنفيذي', false)
        ->assertSee('marketing/team/faisal-alharbi.jpg', false)
        ->assertSee('"@type":"AboutPage"', false);
});

it('does not invent zatca certification claims on the vat landing page', function () {
    $this->get(route('marketing.vat-management'))
        ->assertOk()
        ->assertSee('تنويه مهم', false)
        ->assertDontSee('معتمد من هيئة الزكاة', false)
        ->assertDontSee('ZATCA Phase', false);
});
