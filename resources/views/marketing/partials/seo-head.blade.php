@php
    use App\Support\Http\CanonicalUrl;
    use App\Support\Seo\MarketingPageCatalog;

    /** @var array<string, mixed>|null $seo */
    $seo = $seo ?? MarketingPageCatalog::findBySlug('home');
    $title = $seo['title'] ?? config('seo.default_title');
    $description = $seo['description'] ?? config('seo.default_description');
    $canonical = $canonical ?? MarketingPageCatalog::canonicalUrl($seo ?? MarketingPageCatalog::findBySlug('home'));
    $ogType = $seo['og_type'] ?? 'website';
    $ogImagePath = (string) config('seo.og_image');
    $ogImage = str_starts_with($ogImagePath, 'http') ? $ogImagePath : CanonicalUrl::to($ogImagePath);
    $siteName = (string) config('seo.site_name');
    $robots = (string) ($seo['robots'] ?? config('seo.robots'));
    $ogLocale = (string) config('seo.og_locale');
@endphp
<title>{{ $title }}</title>
<meta name="description" content="{{ $description }}">
<meta name="robots" content="{{ $robots }}">
<link rel="canonical" href="{{ $canonical }}">

<meta property="og:site_name" content="{{ $siteName }}">
<meta property="og:locale" content="{{ $ogLocale }}">
<meta property="og:type" content="{{ $ogType }}">
<meta property="og:title" content="{{ $title }}">
<meta property="og:description" content="{{ $description }}">
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:image" content="{{ $ogImage }}">

<meta name="twitter:card" content="{{ config('seo.twitter_card') }}">
<meta name="twitter:title" content="{{ $title }}">
<meta name="twitter:description" content="{{ $description }}">
<meta name="twitter:image" content="{{ $ogImage }}">
