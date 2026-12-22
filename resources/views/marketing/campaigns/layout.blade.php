@php
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
    $hasTracking = trim((string) config('seo.google_tag_manager_id')) !== ''
        || trim((string) config('seo.google_analytics_id')) !== ''
        || trim((string) config('seo.google_ads_id')) !== '';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#f4f1ea">
    @include('marketing.partials.seo-head', ['seo' => $seo, 'canonical' => $canonical])
    @include('marketing.partials.analytics', ['askConsent' => true])

    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">

    @vite(['resources/css/marketing.css', 'resources/js/campaign.js'])
</head>
<body class="mezan-campaign min-h-screen overflow-x-clip antialiased">
    @if (trim((string) config('seo.google_tag_manager_id')) !== '')
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ config('seo.google_tag_manager_id') }}" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
    @endif

    <header class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-5 pt-6 lg:px-8">
        <a href="{{ route('home', [\App\Support\Locales::QUERY => app()->getLocale()]) }}" aria-label="{{ __('campaigns.layout.home') }}" class="mezan-campaign-logo">
            @include('marketing.partials.logo')
        </a>
        <x-language-switcher variant="globe" :except="['fr']" />
    </header>

    <main>
        @yield('content')
    </main>

    <footer class="mx-auto flex max-w-6xl flex-col items-center gap-3 px-5 pb-28 pt-10 text-xs text-muted-foreground sm:flex-row sm:justify-between lg:px-8 lg:pb-10">
        <p>© {{ date('Y') }} {{ __('campaigns.brand') }}. {{ __('campaigns.layout.rights') }}</p>
        <div class="flex items-center gap-4">
            <a href="{{ $privacyUrl }}" class="mezan-footer-link" target="_blank" rel="noopener">{{ __('campaigns.layout.privacy') }}</a>
            <a href="{{ $termsUrl }}" class="mezan-footer-link" target="_blank" rel="noopener">{{ __('campaigns.layout.terms') }}</a>
        </div>
    </footer>

    <div class="mezan-campaign-sticky" data-campaign-sticky hidden>
        <a href="#lead" data-mezan-cta="sticky_register" class="mezan-campaign-button w-full">
            {{ __('campaigns.layout.cta_sticky') }}
            @include('marketing.partials.icon', ['name' => app()->getLocale() === 'ar' ? 'arrow-left' : 'arrow-right', 'class' => 'size-4'])
        </a>
    </div>

    @if ($hasTracking)
        <div class="mezan-campaign-cookies" data-campaign-consent role="region" aria-label="{{ __('campaigns.layout.privacy') }}" hidden>
            <p class="text-sm leading-6">
                {{ __('campaigns.layout.cookies') }}
                <a href="{{ $privacyUrl }}" target="_blank" rel="noopener" class="font-semibold underline underline-offset-4">{{ __('campaigns.layout.privacy') }}</a>
            </p>
            <div class="mt-3 grid grid-cols-2 gap-2">
                <button type="button" data-consent="all" class="rounded-lg bg-white px-3 py-2 text-sm font-semibold text-navy">{{ __('campaigns.layout.cookies_accept') }}</button>
                <button type="button" data-consent="necessary" class="rounded-lg border border-white/40 px-3 py-2 text-sm font-semibold text-white">{{ __('campaigns.layout.cookies_necessary') }}</button>
            </div>
        </div>
    @endif
</body>
</html>
