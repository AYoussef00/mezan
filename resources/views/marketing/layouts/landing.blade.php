@php
    $navLinks = [
        ['href' => route('home').'#home', 'label' => __('marketing.nav.home')],
        ['href' => route('marketing.about'), 'label' => __('marketing.nav.about')],
        ['href' => route('marketing.accounting-software'), 'label' => __('marketing.nav.accounting')],
        ['href' => route('marketing.invoicing'), 'label' => __('marketing.nav.invoicing')],
        ['href' => route('marketing.financial-reports'), 'label' => __('marketing.nav.reports')],
        ['href' => route('home').'#faq', 'label' => __('marketing.nav.faq')],
    ];
    $localeQuery = [\App\Support\Locales::QUERY => app()->getLocale()];
    $loginUrl = route('login', $localeQuery);
    $registerUrl = $registerUrl ?? (\App\Support\SiteSettings::registrationsEnabled()
        ? route('register', $localeQuery)
        : route('home').'#register');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('marketing.partials.seo-head', ['seo' => $seo, 'canonical' => $canonical])
    @include('marketing.partials.json-ld', ['seo' => $seo, 'canonical' => $canonical])
    @include('marketing.partials.analytics')

    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">

    @vite(['resources/css/marketing.css', 'resources/js/marketing.js'])

    <style>
        [data-mezan-nav-toggle] [data-icon-close] { display: none; }
        [data-mezan-nav-toggle][aria-expanded="true"] [data-icon-menu] { display: none; }
        [data-mezan-nav-toggle][aria-expanded="true"] [data-icon-close] { display: grid; }
    </style>
</head>
<body class="min-h-screen overflow-x-clip bg-background antialiased">
    @if (trim((string) config('seo.google_tag_manager_id')) !== '')
        <!-- Google Tag Manager (noscript) -->
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ config('seo.google_tag_manager_id') }}" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
    @endif

    <header
        data-mezan-nav
        class="fixed inset-x-0 top-0 z-50 border-b border-border bg-background/90 backdrop-blur-lg"
    >
        <div class="mx-auto flex h-18 max-w-7xl items-center justify-between gap-4 px-5 py-3 lg:relative lg:px-8">
            <a href="{{ route('home') }}" aria-label="{{ __('marketing.brand_home') }}">
                @include('marketing.partials.logo')
            </a>
            <nav class="hidden items-center gap-6 lg:absolute lg:left-1/2 lg:flex lg:-translate-x-1/2" aria-label="{{ __('marketing.nav_main') }}">
                @foreach ($navLinks as $link)
                    <a href="{{ $link['href'] }}" class="text-sm font-medium text-foreground/75 transition hover:text-primary">{{ $link['label'] }}</a>
                @endforeach
            </nav>
            <div class="hidden items-center gap-3 lg:flex">
                <a href="{{ $loginUrl }}" class="px-3 text-sm font-semibold text-navy transition hover:text-primary">{{ __('marketing.log_in') }}</a>
                <a href="{{ $registerUrl }}" data-mezan-cta="header_request_account" class="inline-flex h-10 items-center justify-center rounded-lg bg-primary px-5 text-sm font-semibold text-primary-foreground shadow-glow transition hover:bg-primary/90">{{ __('marketing.request_account') }}</a>
                <x-language-switcher variant="globe" :except="['fr']" />
            </div>
            <button type="button" data-mezan-nav-toggle class="grid size-10 place-items-center rounded-lg border border-border bg-card lg:hidden" aria-label="{{ __('marketing.open_menu') }}" aria-expanded="false">
                <span data-icon-menu class="grid place-items-center">@include('marketing.partials.icon', ['name' => 'menu', 'class' => 'size-5 text-navy'])</span>
                <span data-icon-close class="place-items-center">@include('marketing.partials.icon', ['name' => 'x', 'class' => 'size-5 text-navy'])</span>
            </button>
        </div>
        <div data-mezan-nav-panel class="border-t border-border bg-background px-5 pb-6 pt-2 lg:hidden" hidden>
            @foreach ($navLinks as $link)
                <a href="{{ $link['href'] }}" class="block border-b border-border/60 py-4 font-display text-lg text-navy">{{ $link['label'] }}</a>
            @endforeach
            <div class="mt-5 grid grid-cols-2 gap-3">
                <a href="{{ $loginUrl }}" class="inline-flex h-11 items-center justify-center rounded-lg border bg-card text-sm font-semibold text-navy">{{ __('marketing.log_in') }}</a>
                <a href="{{ $registerUrl }}" data-mezan-cta="mobile_request_account" class="inline-flex h-11 items-center justify-center rounded-lg bg-primary text-sm font-semibold text-primary-foreground">{{ __('marketing.request_account') }}</a>
            </div>
            <div class="mt-4 flex justify-start">
                <x-language-switcher variant="globe" :except="['fr']" />
            </div>
        </div>
    </header>

    <main class="pt-24">
        @yield('content')
    </main>

    @include('marketing.partials.landing-footer')
</body>
</html>
