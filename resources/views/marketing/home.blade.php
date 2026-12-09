@php
    $sar = fn (int $n) => number_format($n, 0, '.', ',').' '.__('marketing.currency_suffix');
    $localeQuery = [\App\Support\Locales::QUERY => app()->getLocale()];
    $loginUrl = route('login', $localeQuery);
    // Open trial signup when enabled; otherwise fall back to the interest form.
    $registerUrl = \App\Support\SiteSettings::registrationsEnabled()
        ? route('register', $localeQuery)
        : '#register';
    $rtl = \App\Support\Locales::isRtl();
    $ctaArrow = $rtl ? 'arrow-left' : 'arrow-right';
    $ctaArrowMotion = $rtl
        ? 'size-4 transition group-hover:-translate-x-1'
        : 'size-4 transition group-hover:translate-x-1';
    $underlineAnchor = $rtl ? 'right-0' : 'left-0';

    $navLinks = [
        ['href' => '#home', 'label' => __('marketing.nav.home')],
        ['href' => '#features', 'label' => __('marketing.nav.features')],
        ['href' => '#solutions', 'label' => __('marketing.nav.solutions')],
        ['href' => '#how', 'label' => __('marketing.nav.how')],
        ['href' => '#faq', 'label' => __('marketing.nav.faq')],
    ];

    $faqItems = [
        ['q' => __('marketing.faq.q1'), 'a' => __('marketing.faq.a1')],
        ['q' => __('marketing.faq.q2'), 'a' => __('marketing.faq.a2')],
        ['q' => __('marketing.faq.q3'), 'a' => __('marketing.faq.a3')],
        ['q' => __('marketing.faq.q4'), 'a' => __('marketing.faq.a4')],
        ['q' => __('marketing.faq.q5'), 'a' => __('marketing.faq.a5')],
    ];

    $activityLabels = \App\Support\InterestRequestOptions::activityLabels();
    $teamSizeLabels = \App\Support\InterestRequestOptions::teamSizeLabels();
    $needLabels = \App\Support\InterestRequestOptions::needLabels();

    $inputClass = 'h-12 w-full rounded-lg border border-input bg-card px-4 text-sm outline-none transition placeholder:text-muted-foreground/60 focus:border-primary focus:ring-4 focus:ring-primary/10';

    $seo = \App\Support\Seo\MarketingPageCatalog::findBySlug('home');
    $canonical = \App\Support\Seo\MarketingPageCatalog::canonicalUrl($seo);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('marketing.partials.seo-head', ['seo' => $seo, 'canonical' => $canonical])
    @include('marketing.partials.json-ld', ['seo' => $seo, 'canonical' => $canonical, 'faqItems' => $faqItems])
    @include('marketing.partials.analytics')

    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">

    {{-- Fonts are self-hosted via Vite/Bunny (see vite.config.js). Avoid Google Fonts CDN for CSP + LCP. --}}

    @vite(['resources/css/marketing.css', 'resources/js/marketing.js'])

    <style>
        [data-mezan-nav-toggle] [data-icon-close] { display: none; }
        [data-mezan-nav-toggle][aria-expanded="true"] [data-icon-menu] { display: none; }
        [data-mezan-nav-toggle][aria-expanded="true"] [data-icon-close] { display: grid; }
    </style>
</head>
<body class="min-h-screen overflow-x-clip bg-background antialiased">
    @if (trim((string) config('seo.google_tag_manager_id')) !== '')
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ config('seo.google_tag_manager_id') }}" height="0" width="0" style="display:none;visibility:hidden" title="GTM"></iframe></noscript>
    @endif
    <header
        data-mezan-nav
        class="fixed inset-x-0 top-0 z-50 border-b border-transparent bg-transparent transition duration-300 data-[open=true]:border-border data-[open=true]:bg-background/85 data-[open=true]:backdrop-blur-lg data-[scrolled=true]:border-border data-[scrolled=true]:bg-background/85 data-[scrolled=true]:backdrop-blur-lg"
    >
        <div class="mx-auto flex h-18 max-w-7xl items-center justify-between gap-4 px-5 py-3 lg:relative lg:px-8">
            <a href="#home" aria-label="{{ __('marketing.brand_home') }}">
                @include('marketing.partials.logo')
            </a>

            <nav class="hidden items-center gap-8 lg:absolute lg:left-1/2 lg:flex lg:-translate-x-1/2" aria-label="{{ __('marketing.nav_main') }}">
                @foreach ($navLinks as $link)
                    <a href="{{ $link['href'] }}" class="text-sm font-medium text-foreground/75 transition hover:text-primary">{{ $link['label'] }}</a>
                @endforeach
            </nav>

            <div class="hidden items-center gap-3 lg:flex">
                <a href="{{ $loginUrl }}" class="px-3 text-sm font-semibold text-navy transition hover:text-primary">{{ __('marketing.log_in') }}</a>
                <a href="{{ $registerUrl }}" data-mezan-cta="header_request_account" class="group inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-primary px-5 text-sm font-semibold text-primary-foreground shadow-glow transition duration-300 hover:-translate-y-0.5 hover:bg-primary/90">
                    {{ __('marketing.request_account') }}
                    @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => $ctaArrowMotion])
                </a>
                <x-language-switcher variant="globe" :except="['fr']" />
            </div>

            <button
                type="button"
                data-mezan-nav-toggle
                class="grid size-10 place-items-center rounded-lg border border-border bg-card lg:hidden"
                aria-label="{{ __('marketing.open_menu') }}"
                aria-expanded="false"
            >
                <span data-icon-menu class="grid place-items-center">
                    @include('marketing.partials.icon', ['name' => 'menu', 'class' => 'size-5 text-navy'])
                </span>
                <span data-icon-close class="place-items-center">
                    @include('marketing.partials.icon', ['name' => 'x', 'class' => 'size-5 text-navy'])
                </span>
            </button>
        </div>

        <div data-mezan-nav-panel class="border-t border-border bg-background px-5 pb-6 pt-2 lg:hidden" hidden>
            @foreach ($navLinks as $link)
                <a href="{{ $link['href'] }}" class="block border-b border-border/60 py-4 font-display text-lg text-navy">{{ $link['label'] }}</a>
            @endforeach
            <div class="mt-5 grid grid-cols-2 gap-3">
                <a href="{{ $loginUrl }}" class="inline-flex h-11 w-full items-center justify-center rounded-lg border bg-card text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">{{ __('marketing.log_in') }}</a>
                <a href="{{ $registerUrl }}" class="group inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-primary text-sm font-semibold text-primary-foreground shadow-glow transition hover:bg-primary/90">
                    {{ __('marketing.request_account') }}
                    @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-4'])
                </a>
            </div>
            <div class="mt-4 flex justify-start">
                <x-language-switcher variant="globe" :except="['fr']" />
            </div>
        </div>
    </header>

    <main>
        {{-- Hero --}}
        <section id="home" class="relative overflow-hidden pb-16 pt-28 lg:pb-28 lg:pt-36">
            <div class="pattern-geo absolute inset-0 mask-[radial-gradient(70%_60%_at_30%_30%,black,transparent)]" aria-hidden="true"></div>
            <div class="absolute -left-40 top-20 size-[520px] rounded-full bg-mint blur-3xl" aria-hidden="true"></div>

            <div class="relative mx-auto grid max-w-7xl items-center gap-14 px-5 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] lg:px-8">
                <div class="mezan-fade-up">
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="mezan-accent-dot size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        {{ __('marketing.hero.eyebrow') }}
                    </p>
                    <h1 class="mt-5 text-4xl font-bold leading-[1.35] text-navy sm:text-5xl lg:text-[3.35rem] lg:leading-[1.3]">
                        {{ __('marketing.hero.title_line1') }}
                        <br>
                        <span class="relative text-primary">
                            {{ __('marketing.hero.title_line2') }}
                            <svg viewBox="0 0 100 8" class="absolute -bottom-2 {{ $underlineAnchor }} h-2 w-full" preserveAspectRatio="none" aria-hidden="true">
                                <path d="M2 6 Q50 0 98 5" class="mezan-underline-draw stroke-gold" stroke-width="2.5" fill="none" stroke-linecap="round"></path>
                            </svg>
                        </span>
                    </h1>
                    <p class="mt-6 max-w-xl text-lg leading-9 text-muted-foreground">
                        {{ __('marketing.hero.lede') }}
                    </p>
                    <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                        <a href="{{ $registerUrl }}" data-mezan-cta="hero_request_account" class="group inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow transition duration-300 hover:-translate-y-0.5 hover:bg-primary/90">
                            {{ __('marketing.request_activation') }}
                            @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => $ctaArrowMotion])
                        </a>
                        <a href="#features" data-mezan-cta="hero_learn_more" class="inline-flex h-12 items-center justify-center rounded-lg border bg-card px-6 text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">{{ __('marketing.learn_mezan') }}</a>
                    </div>
                    <div class="mt-8 flex items-center gap-3 text-sm text-muted-foreground">
                        <span class="mezan-icon-pad mezan-icon-pad--glow grid size-8 place-items-center rounded-full bg-mint">
                            @include('marketing.partials.icon', ['name' => 'shield-check', 'class' => 'size-4 text-primary'])
                        </span>
                        {{ __('marketing.hero.trust') }}
                    </div>
                </div>

                <div id="register" class="relative mezan-fade-up-slow scroll-mt-28">
                    <div class="overflow-hidden rounded-xl border bg-card shadow-float">
                        <div class="flex items-center gap-3 border-b bg-muted/70 px-3 py-2" dir="ltr">
                            <div class="flex gap-1.5">
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                            </div>
                            <div class="mx-auto rounded-md bg-card px-6 py-0.5 text-[10px] text-muted-foreground">{{ __('marketing.form.url_bar') }}</div>
                        </div>

                        <div class="relative p-5 sm:p-7">
                            <div class="absolute -left-10 top-8 size-36 rounded-full bg-mint/70 blur-2xl" aria-hidden="true"></div>
                            <div class="absolute -right-8 bottom-6 size-28 rounded-full bg-gold/20 blur-2xl" aria-hidden="true"></div>

                            <div data-mezan-contact-success class="relative flex min-h-[340px] flex-col items-center justify-center text-center" hidden>
                                <span class="grid size-16 place-items-center rounded-full bg-mint text-primary">
                                    @include('marketing.partials.icon', ['name' => 'check-circle', 'class' => 'size-8'])
                                </span>
                                <h3 class="mt-6 text-2xl font-bold text-navy">{{ __('marketing.form.success_title') }}</h3>
                                <p class="mt-3 max-w-sm leading-8 text-muted-foreground">{{ __('marketing.form.success_body') }}</p>
                                <button type="button" data-mezan-contact-reset class="mt-6 text-sm font-semibold text-primary underline-offset-4 hover:underline">{{ __('marketing.form.success_reset') }}</button>
                            </div>

                            <form
                                data-mezan-contact
                                class="relative space-y-3.5"
                                novalidate
                                data-msg-name="{{ __('marketing.form.error_name') }}"
                                data-msg-company="{{ __('marketing.form.error_company') }}"
                                data-msg-phone="{{ __('marketing.form.error_phone') }}"
                                data-msg-email="{{ __('marketing.form.error_email') }}"
                                data-msg-activity="{{ __('marketing.form.error_activity') }}"
                                data-msg-size="{{ __('marketing.form.error_size') }}"
                                data-msg-needs="{{ __('marketing.form.error_needs') }}"
                                data-msg-generic="{{ __('marketing.form.error_generic') }}"
                                data-msg-csrf="{{ __('marketing.form.error_csrf') }}"
                                data-activities="{{ e(json_encode(array_keys($activityLabels), JSON_UNESCAPED_UNICODE)) }}"
                                data-team-sizes="{{ e(json_encode(array_keys($teamSizeLabels), JSON_UNESCAPED_UNICODE)) }}"
                                data-needs="{{ e(json_encode(array_keys($needLabels), JSON_UNESCAPED_UNICODE)) }}"
                            >
                                <div>
                                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                                        {{ __('marketing.form.eyebrow') }}
                                    </p>
                                    <h2 class="mt-2 text-2xl font-bold text-navy">{{ __('marketing.form.title') }}</h2>
                                    <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ __('marketing.form.lede') }}</p>
                                </div>

                                <div class="grid gap-4 sm:grid-cols-2">
                                    <div class="space-y-1.5">
                                        <label for="name" class="text-sm font-semibold text-navy">{{ __('marketing.form.name') }}</label>
                                        <input id="name" name="name" type="text" class="{{ $inputClass }}" placeholder="{{ __('marketing.form.name_ph') }}" autocomplete="name">
                                        <p data-error-for="name" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label for="company" class="text-sm font-semibold text-navy">{{ __('marketing.form.company') }}</label>
                                        <input id="company" name="company" type="text" class="{{ $inputClass }}" placeholder="{{ __('marketing.form.company_ph') }}" autocomplete="organization">
                                        <p data-error-for="company" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label for="phone" class="text-sm font-semibold text-navy">{{ __('marketing.form.phone') }}</label>
                                        <input id="phone" name="phone" type="tel" dir="ltr" class="{{ $inputClass }} text-start" placeholder="{{ __('marketing.form.phone_ph') }}" autocomplete="tel">
                                        <p data-error-for="phone" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label for="email" class="text-sm font-semibold text-navy">{{ __('marketing.form.email') }}</label>
                                        <input id="email" name="email" type="email" dir="ltr" class="{{ $inputClass }} text-start" placeholder="{{ __('marketing.form.email_ph') }}" autocomplete="email">
                                        <p data-error-for="email" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                </div>

                                <div class="space-y-1.5">
                                    <span class="text-sm font-semibold text-navy">{{ __('marketing.form.activity') }}</span>
                                    <div data-field="activity" class="flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('marketing.form.activity_aria') }}">
                                        @foreach ($activityLabels as $value => $label)
                                            <button type="button" data-chip data-value="{{ $value }}" aria-checked="false" class="rounded-lg border border-border px-3 py-1.5 text-sm transition hover:border-primary/40">{{ $label }}</button>
                                        @endforeach
                                    </div>
                                    <p data-error-for="activity" class="text-xs text-destructive" hidden role="alert"></p>
                                </div>

                                <div class="space-y-1.5">
                                    <span class="text-sm font-semibold text-navy">{{ __('marketing.form.team_size') }}</span>
                                    <div data-field="size" class="flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('marketing.form.team_size_aria') }}">
                                        @foreach ($teamSizeLabels as $value => $label)
                                            <button type="button" data-chip data-value="{{ $value }}" aria-checked="false" class="rounded-lg border border-border px-3 py-1.5 text-sm transition hover:border-primary/40">{{ $label }}</button>
                                        @endforeach
                                    </div>
                                    <p data-error-for="size" class="text-xs text-destructive" hidden role="alert"></p>
                                </div>

                                <div class="space-y-1.5">
                                    <span class="text-sm font-semibold text-navy">{{ __('marketing.form.needs') }}</span>
                                    <div data-field="needs" data-multi="true" class="flex flex-wrap gap-2" role="group" aria-label="{{ __('marketing.form.needs_aria') }}">
                                        @foreach ($needLabels as $value => $label)
                                            <button type="button" data-chip data-value="{{ $value }}" aria-checked="false" class="rounded-lg border border-border px-3 py-1.5 text-sm transition hover:border-primary/40">{{ $label }}</button>
                                        @endforeach
                                    </div>
                                    <p data-error-for="needs" class="text-xs text-destructive" hidden role="alert"></p>
                                </div>

                                <button type="submit" class="group inline-flex h-12 w-full items-center justify-center gap-2 rounded-lg bg-primary font-semibold text-primary-foreground shadow-glow transition hover:-translate-y-0.5 hover:bg-primary/90">
                                    {{ __('marketing.form.submit') }}
                                    <span class="inline-block transition {{ $rtl ? 'group-hover:-translate-x-1' : 'group-hover:translate-x-1' }}" aria-hidden="true">{{ $rtl ? '←' : '→' }}</span>
                                </button>
                                <p class="text-center text-xs leading-6 text-muted-foreground">{{ __('marketing.form.footnote') }}</p>
                            </form>
                        </div>
                    </div>

                    <div class="absolute {{ $rtl ? '-left-3 lg:-left-8' : '-right-3 lg:-right-8' }} top-1/4 z-10 hidden w-36 animate-float-slow rounded-xl border bg-navy p-3 text-navy-foreground shadow-float sm:block">
                        <p class="text-[11px] text-navy-foreground/70">{{ __('marketing.form.quick_reply') }}</p>
                        <p class="font-display text-base font-bold text-gold">{{ __('marketing.form.business_day') }}</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- Values / Solutions --}}
        <section id="solutions" class="border-y border-border bg-card py-20">
            <div class="mx-auto max-w-7xl px-5 lg:px-8">
                <div class="mezan-reveal mx-auto max-w-2xl text-center" data-mezan-reveal>
                    <h2 class="text-3xl font-bold text-navy sm:text-4xl">{{ __('marketing.values.title') }}</h2>
                    <p class="mt-4 text-lg leading-8 text-muted-foreground">{{ __('marketing.values.lede') }}</p>
                </div>
                <div class="mt-14 grid gap-px overflow-hidden rounded-2xl border border-border bg-border sm:grid-cols-2 lg:grid-cols-4">
                    @php
                        $values = [
                            ['icon' => 'eye', 'title' => __('marketing.values.clearer_title'), 'desc' => __('marketing.values.clearer_desc')],
                            ['icon' => 'layout-grid', 'title' => __('marketing.values.organized_title'), 'desc' => __('marketing.values.organized_desc')],
                            ['icon' => 'timer', 'title' => __('marketing.values.followup_title'), 'desc' => __('marketing.values.followup_desc')],
                            ['icon' => 'lightbulb', 'title' => __('marketing.values.decisions_title'), 'desc' => __('marketing.values.decisions_desc')],
                        ];
                    @endphp
                    @foreach ($values as $i => $value)
                        <div class="mezan-reveal group h-full bg-card p-8 transition hover:bg-ivory" data-mezan-reveal @if ($i) data-delay="{{ $i * 90 }}" @endif>
                            <span class="mezan-icon-pad mezan-icon-pad--live grid size-12 place-items-center rounded-lg border border-gold/40 bg-ivory text-primary transition group-hover:bg-primary group-hover:text-primary-foreground">
                                @include('marketing.partials.icon', ['name' => $value['icon'], 'class' => 'size-5'])
                            </span>
                            <h3 class="mt-6 text-lg font-bold text-navy">{{ $value['title'] }}</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">{{ $value['desc'] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Features --}}
        <section id="features" class="py-24">
            <div class="mx-auto max-w-7xl px-5 lg:px-8">
                <div class="mezan-reveal max-w-2xl" data-mezan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="mezan-accent-dot size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        {{ __('marketing.features.eyebrow') }}
                    </p>
                    <h2 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl">{{ __('marketing.features.title') }}</h2>
                    <p class="mt-4 max-w-2xl text-lg leading-8 text-muted-foreground">{{ __('marketing.features.lede') }}</p>
                </div>

                <div class="mt-14 grid gap-5 md:grid-cols-2 lg:grid-cols-6">
                    <div class="mezan-reveal lg:col-span-4 lg:row-span-2" data-mezan-reveal>
                        <div class="group relative flex h-full flex-col overflow-hidden rounded-2xl border border-navy bg-brand-gradient p-7 text-navy-foreground shadow-soft transition duration-300 hover:-translate-y-1 hover:shadow-float">
                            <div class="pattern-geo-light absolute inset-0" aria-hidden="true"></div>
                            <div class="relative">
                                <span class="mezan-icon-pad mezan-icon-pad--live grid size-11 place-items-center rounded-lg bg-navy-foreground/10 text-gold">
                                    @include('marketing.partials.icon', ['name' => 'calculator', 'class' => 'size-5'])
                                </span>
                                <p class="mt-5 text-xs font-semibold tracking-wide text-gold">{{ __('marketing.features.accounting_eyebrow') }}</p>
                                <h3 class="mt-2 text-xl font-bold text-navy-foreground">{{ __('marketing.features.accounting_title') }}</h3>
                                <p class="mt-2 leading-7 text-navy-foreground/75">{{ __('marketing.features.accounting_desc') }}</p>
                            </div>
                            <div class="relative mt-6 grid flex-1 gap-3 sm:grid-cols-2">
                                <div class="rounded-xl border border-navy-foreground/10 bg-navy-foreground/5 p-4">
                                    <p class="text-xs text-navy-foreground/60">{{ __('marketing.features.trial_balance') }}</p>
                                    @foreach ([[__('marketing.features.assets'), '2,480,000'], [__('marketing.features.liabilities'), '1,120,500'], [__('marketing.features.equity'), '1,359,500']] as $row)
                                        <div class="mt-2.5 flex justify-between text-sm">
                                            <span>{{ $row[0] }}</span>
                                            <span class="font-semibold text-gold">{{ $row[1] }}</span>
                                        </div>
                                    @endforeach
                                    <div class="mt-3 border-t border-navy-foreground/10 pt-2 text-xs text-gold">{{ __('marketing.features.balanced') }}</div>
                                </div>
                                <div class="rounded-xl border border-navy-foreground/10 bg-navy-foreground/5 p-4">
                                    <p class="mb-2 text-xs text-navy-foreground/60">{{ __('marketing.features.revenue_vs_expense') }}</p>
                                    <div class="h-28 [&_span]:text-navy-foreground/50">
                                        @include('marketing.partials.cashflow-chart')
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mezan-reveal lg:col-span-2" data-mezan-reveal data-delay="80">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="mezan-icon-pad mezan-icon-pad--live grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'file-text', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">{{ __('marketing.features.invoicing_eyebrow') }}</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">{{ __('marketing.features.invoicing_title') }}</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">{{ __('marketing.features.invoicing_desc') }}</p>
                            <div class="mt-6 space-y-2">
                                @foreach ([['INV-2048', 'paid'], ['INV-2047', 'due']] as $inv)
                                    <div class="flex items-center justify-between rounded-lg border bg-ivory px-3 py-2 text-xs">
                                        <span dir="ltr" class="text-muted-foreground">{{ $inv[0] }}</span>
                                        @include('marketing.partials.status-pill', ['status' => $inv[1]])
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="mezan-reveal lg:col-span-2" data-mezan-reveal data-delay="140">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="mezan-icon-pad mezan-icon-pad--live grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'trending-up', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">{{ __('marketing.features.sales_eyebrow') }}</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">{{ __('marketing.features.sales_title') }}</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">{{ __('marketing.features.sales_desc') }}</p>
                            <div class="mt-6 flex items-end justify-between gap-3 rounded-lg border bg-ivory p-3">
                                <div>
                                    <p class="text-[11px] text-muted-foreground">{{ __('marketing.features.month_sales') }}</p>
                                    <p class="font-display font-bold text-navy">{{ $sar(318400) }}</p>
                                </div>
                                @include('marketing.partials.sparkline', ['up' => true, 'class' => 'w-24'])
                            </div>
                        </div>
                    </div>

                    <div class="mezan-reveal lg:col-span-2" data-mezan-reveal>
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="mezan-icon-pad mezan-icon-pad--live grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'shopping-bag', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">{{ __('marketing.features.purchases_eyebrow') }}</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">{{ __('marketing.features.purchases_title') }}</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">{{ __('marketing.features.purchases_desc') }}</p>
                            <div class="mt-6 space-y-2 text-xs">
                                <div class="flex justify-between border-b border-border pb-2">
                                    <span class="text-muted-foreground">{{ __('marketing.features.open_pos') }}</span>
                                    <b class="text-navy">6</b>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-muted-foreground">{{ __('marketing.features.vendor_payables') }}</span>
                                    <b class="text-navy">{{ $sar(96200) }}</b>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mezan-reveal lg:col-span-2" data-mezan-reveal data-delay="80">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="mezan-icon-pad mezan-icon-pad--live grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'pie-chart', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">{{ __('marketing.features.reports_eyebrow') }}</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">{{ __('marketing.features.reports_title') }}</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">{{ __('marketing.features.reports_desc') }}</p>
                            <div class="mt-6 flex flex-wrap gap-2">
                                @foreach ([__('marketing.features.income_statement'), __('marketing.features.balance_sheet'), __('marketing.features.cash_flow'), __('marketing.features.aging')] as $report)
                                    <span class="rounded-md border bg-ivory px-2.5 py-1 text-xs text-navy">{{ $report }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="mezan-reveal md:col-span-2 lg:col-span-2" data-mezan-reveal data-delay="140">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="mezan-icon-pad mezan-icon-pad--live grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'percent', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">{{ __('marketing.features.tax_eyebrow') }}</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">{{ __('marketing.features.tax_title') }}</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">{{ __('marketing.features.tax_desc') }}</p>
                            <div class="mt-6 grid grid-cols-2 gap-2 text-center text-xs">
                                <div class="rounded-lg bg-mint p-2.5">
                                    <p class="text-muted-foreground">{{ __('marketing.features.output_vat') }}</p>
                                    <b class="text-primary">48,120</b>
                                </div>
                                <div class="rounded-lg border border-gold/40 bg-ivory p-2.5">
                                    <p class="text-muted-foreground">{{ __('marketing.features.input_vat') }}</p>
                                    <b class="text-navy">21,540</b>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Showcase --}}
        <section class="relative overflow-hidden bg-navy py-24 text-navy-foreground" data-mezan-showcase>
            <div class="pattern-geo-light absolute inset-0 mask-[linear-gradient(to_bottom,black,transparent)]" aria-hidden="true"></div>
            <div class="relative mx-auto max-w-6xl px-5 lg:px-8">
                <div class="mezan-reveal mx-auto max-w-2xl text-center" data-mezan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-gold">
                        <span class="mezan-accent-dot size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        {{ __('marketing.showcase.eyebrow') }}
                    </p>
                    <h2 class="mt-4 text-3xl font-bold leading-snug sm:text-4xl">{{ __('marketing.showcase.title') }}</h2>
                    <p class="mx-auto mt-4 max-w-2xl text-lg leading-8 text-navy-foreground/75">{{ __('marketing.showcase.lede') }}</p>
                </div>

                <div class="mx-auto mt-10 flex max-w-full gap-1 overflow-x-auto rounded-xl border border-navy-foreground/10 bg-navy-foreground/5 p-1 sm:w-fit" role="tablist" aria-label="{{ __('marketing.showcase.tabs_aria') }}">
                    @php
                        // Demo-only product shots for marketing display (not live tenant data).
                        $showcaseTabs = [
                            ['label' => __('marketing.showcase.dashboard'), 'url' => 'app.mezan.sa/dashboard', 'image' => 'dashboard.png', 'alt' => __('marketing.showcase.alt_dashboard')],
                            ['label' => __('marketing.showcase.journal'), 'url' => 'app.mezan.sa/journal', 'image' => 'journal.png', 'alt' => __('marketing.showcase.alt_journal')],
                            ['label' => __('marketing.showcase.invoices'), 'url' => 'app.mezan.sa/invoices', 'image' => 'invoices.png', 'alt' => __('marketing.showcase.alt_invoices')],
                            ['label' => __('marketing.showcase.customers'), 'url' => 'app.mezan.sa/customers', 'image' => 'customers.png', 'alt' => __('marketing.showcase.alt_customers')],
                            ['label' => __('marketing.showcase.purchases'), 'url' => 'app.mezan.sa/purchases', 'image' => 'purchases.png', 'alt' => __('marketing.showcase.alt_purchases')],
                            ['label' => __('marketing.showcase.reports'), 'url' => 'app.mezan.sa/reports', 'image' => 'reports.png', 'alt' => __('marketing.showcase.alt_reports')],
                        ];
                    @endphp
                    @foreach ($showcaseTabs as $i => $tab)
                        <button
                            type="button"
                            role="tab"
                            data-showcase-tab
                            data-url="{{ $tab['url'] }}"
                            aria-selected="{{ $i === 0 ? 'true' : 'false' }}"
                            class="shrink-0 rounded-lg px-4 py-2 text-sm font-medium transition {{ $i === 0 ? 'bg-gold text-navy' : 'text-navy-foreground/70 hover:text-navy-foreground' }}"
                        >{{ $tab['label'] }}</button>
                    @endforeach
                </div>

                <div class="mezan-reveal mt-8 text-foreground" data-mezan-reveal>
                    <div class="overflow-hidden rounded-xl border border-border bg-card shadow-float">
                        <div class="flex items-center gap-3 border-b bg-muted/70 px-3 py-2" dir="ltr">
                            <div class="flex gap-1.5">
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                            </div>
                            <div data-showcase-url class="mx-auto rounded-md bg-card px-6 py-0.5 text-[10px] text-muted-foreground">app.mezan.sa/dashboard</div>
                        </div>
                        @foreach ($showcaseTabs as $i => $tab)
                            <div data-showcase-panel class="bg-ivory" @if ($i > 0) hidden @endif>
                                <img
                                    src="{{ asset('marketing/screenshots/'.$tab['image']) }}"
                                    alt="{{ $tab['alt'] }}"
                                    width="1280"
                                    height="800"
                                    class="block h-auto w-full"
                                    loading="{{ $i === 0 ? 'eager' : 'lazy' }}"
                                    decoding="async"
                                >
                                <p class="border-t border-border/70 bg-muted/40 px-4 py-2 text-center text-[11px] text-muted-foreground">
                                    {{ __('marketing.showcase.demo_note') }}
                                </p>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        {{-- How --}}
        <section id="how" class="py-24">
            <div class="mx-auto max-w-6xl px-5 lg:px-8">
                <div class="mezan-reveal text-center" data-mezan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="mezan-accent-dot size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        {{ __('marketing.how.eyebrow') }}
                    </p>
                    <h2 class="mt-4 text-3xl font-bold text-navy sm:text-4xl">{{ __('marketing.how.title') }}</h2>
                    <p class="mx-auto mt-4 max-w-2xl text-lg leading-8 text-muted-foreground">{{ __('marketing.how.lede') }}</p>
                </div>
                <div class="relative mt-16 grid gap-10 md:grid-cols-3 md:gap-8">
                    <div class="absolute inset-x-[16%] top-8 hidden h-px bg-linear-to-l from-primary via-gold to-primary md:block" aria-hidden="true"></div>
                    <div class="absolute bottom-8 {{ $rtl ? 'right-8' : 'left-8' }} top-8 w-px bg-linear-to-b from-primary via-gold to-primary md:hidden" aria-hidden="true"></div>
                    @php
                        $steps = [
                            ['n' => '01', 't' => __('marketing.how.step1_title'), 'd' => __('marketing.how.step1_desc')],
                            ['n' => '02', 't' => __('marketing.how.step2_title'), 'd' => __('marketing.how.step2_desc')],
                            ['n' => '03', 't' => __('marketing.how.step3_title'), 'd' => __('marketing.how.step3_desc')],
                        ];
                    @endphp
                    @foreach ($steps as $i => $step)
                        <div class="mezan-reveal relative flex gap-5 md:flex-col md:items-center md:text-center" data-mezan-reveal @if ($i) data-delay="{{ $i * 150 }}" @endif>
                            <span class="mezan-step-mark relative z-10 grid size-16 shrink-0 rotate-45 place-items-center rounded-xl border-2 border-primary bg-background shadow-soft">
                                <span class="-rotate-45 font-display text-lg font-bold text-primary">{{ $step['n'] }}</span>
                            </span>
                            <div class="md:mt-6">
                                <h3 class="text-xl font-bold text-navy">{{ $step['t'] }}</h3>
                                <p class="mt-2 leading-7 text-muted-foreground">{{ $step['d'] }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Saudi --}}
        <section class="py-12 lg:py-20">
            <div class="mx-auto max-w-7xl px-5 lg:px-8">
                <div class="relative grid gap-12 overflow-hidden rounded-3xl border border-border bg-mint/60 p-8 sm:p-12 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:p-16">
                    <div class="pattern-geo absolute inset-0 opacity-70" aria-hidden="true"></div>
                    <div class="mezan-reveal relative" data-mezan-reveal>
                        <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                            <span class="mezan-accent-dot size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                            {{ __('marketing.saudi.eyebrow') }}
                        </p>
                        <h2 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl">{{ __('marketing.saudi.title') }}</h2>
                        <p class="mt-5 text-lg leading-9 text-muted-foreground">{{ __('marketing.saudi.lede') }}</p>
                        <div class="mt-8 inline-flex items-center gap-3 rounded-xl border border-gold/50 bg-card px-5 py-4 shadow-soft">
                            <span class="font-display text-3xl font-bold text-gold">{{ __('marketing.saudi.sar_label') }}</span>
                            <span class="text-sm whitespace-pre-line text-muted-foreground">{{ __('marketing.saudi.sar_note') }}</span>
                        </div>
                    </div>
                    <div class="relative grid gap-3 sm:grid-cols-2">
                        @php
                            $saudiItems = [
                                ['icon' => 'coins', 'title' => __('marketing.saudi.sar_title'), 'desc' => __('marketing.saudi.sar_desc'), 'wide' => false],
                                ['icon' => 'workflow', 'title' => __('marketing.saudi.workflow_title'), 'desc' => __('marketing.saudi.workflow_desc'), 'wide' => false],
                                ['icon' => 'percent', 'title' => __('marketing.saudi.vat_title'), 'desc' => __('marketing.saudi.vat_desc'), 'wide' => false],
                                ['icon' => 'building', 'title' => __('marketing.saudi.multi_title'), 'desc' => __('marketing.saudi.multi_desc'), 'wide' => false],
                                ['icon' => 'languages', 'title' => __('marketing.saudi.arabic_title'), 'desc' => __('marketing.saudi.arabic_desc'), 'wide' => true],
                            ];
                        @endphp
                        @foreach ($saudiItems as $i => $item)
                            <div class="mezan-reveal {{ $item['wide'] ? 'sm:col-span-2' : '' }}" data-mezan-reveal @if ($i) data-delay="{{ $i * 70 }}" @endif>
                                <div class="group flex h-full gap-4 rounded-xl border border-border bg-card p-5 transition hover:border-primary/40 hover:shadow-soft">
                                    <span class="mezan-icon-pad mezan-icon-pad--live grid size-10 shrink-0 place-items-center rounded-lg bg-navy text-gold">
                                        @include('marketing.partials.icon', ['name' => $item['icon'], 'class' => 'size-5'])
                                    </span>
                                    <div class="min-w-0">
                                        <h3 class="font-bold text-navy">{{ $item['title'] }}</h3>
                                        <p class="mt-1 text-sm leading-6 text-muted-foreground">{{ $item['desc'] }}</p>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        {{-- Final CTA --}}
        <section class="px-5 py-12 lg:px-8 lg:py-20">
            <div class="relative mx-auto max-w-7xl overflow-hidden rounded-3xl bg-brand-gradient px-6 py-16 text-center text-navy-foreground sm:px-12 lg:py-24">
                <div class="pattern-geo-light absolute inset-0" aria-hidden="true"></div>
                <svg viewBox="0 0 200 120" class="absolute -bottom-6 left-1/2 w-[520px] -translate-x-1/2 opacity-15" aria-hidden="true">
                    <path d="M100 10v100M30 35h140M60 110h80" class="stroke-gold" stroke-width="2" fill="none"></path>
                    <path d="M15 70a15 15 0 0 0 30 0L30 35zM155 70a15 15 0 0 0 30 0L170 35z" class="fill-gold"></path>
                </svg>
                <div class="mezan-reveal relative mx-auto max-w-3xl" data-mezan-reveal>
                    <h2 class="text-3xl font-bold leading-snug sm:text-5xl sm:leading-tight">{{ __('marketing.cta.title') }}</h2>
                    <p class="mx-auto mt-6 max-w-xl text-lg leading-9 text-navy-foreground/80">{{ __('marketing.cta.lede') }}</p>
                    <a href="{{ $registerUrl }}" class="group mt-9 inline-flex h-14 items-center justify-center gap-2 rounded-lg bg-gold px-9 text-base font-semibold text-navy transition duration-300 hover:-translate-y-0.5 hover:bg-gold/90">
                        {{ __('marketing.cta.button') }}
                        @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => $ctaArrowMotion])
                    </a>
                    <p class="mt-5 text-sm text-navy-foreground/65">{{ __('marketing.cta.footnote') }}</p>
                </div>
            </div>
        </section>

        {{-- FAQ --}}
        <section id="faq" class="py-20">
            <div class="mx-auto max-w-3xl px-5 lg:px-8">
                <div class="mezan-reveal text-center" data-mezan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="mezan-accent-dot size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        {{ __('marketing.faq.eyebrow') }}
                    </p>
                    <h2 class="mt-4 text-3xl font-bold text-navy sm:text-4xl">{{ __('marketing.faq.title') }}</h2>
                    <p class="mx-auto mt-4 max-w-xl text-lg leading-8 text-muted-foreground">{{ __('marketing.faq.lede') }}</p>
                </div>
                <div class="mt-10 divide-y divide-border rounded-2xl border border-border bg-card">
                    @foreach ($faqItems as $item)
                        <details class="group p-6 [&_summary::-webkit-details-marker]:hidden">
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-display font-semibold text-navy">
                                {{ $item['q'] }}
                                <span class="grid size-7 shrink-0 place-items-center rounded-md border border-border text-primary transition group-open:rotate-45">+</span>
                            </summary>
                            <p class="mt-3 leading-8 text-muted-foreground">{{ $item['a'] }}</p>
                        </details>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Contact --}}
        <section id="contact" class="py-20">
            <div class="mx-auto max-w-6xl px-5 lg:px-8">
                <div class="mezan-reveal grid overflow-hidden rounded-2xl border border-border bg-card shadow-float lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]" data-mezan-reveal>
                    <div class="p-8 sm:p-12">
                        <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                            <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                            {{ __('marketing.contact.eyebrow') }}
                        </p>
                        <h2 class="mt-4 text-3xl font-bold text-navy sm:text-4xl">{{ __('marketing.contact.title') }}</h2>
                        <p class="mt-4 max-w-xl text-lg leading-8 text-muted-foreground">{{ __('marketing.contact.lede') }}</p>
                        <a href="{{ $registerUrl }}" class="group mt-8 inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow transition hover:-translate-y-0.5 hover:bg-primary/90">
                            {{ __('marketing.request_activation') }}
                            @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => $ctaArrowMotion])
                        </a>
                    </div>
                    <aside class="relative overflow-hidden bg-brand-gradient p-8 text-navy-foreground sm:p-10">
                        <div class="pattern-geo-light absolute inset-0" aria-hidden="true"></div>
                        <div class="relative">
                            <p class="text-xs font-semibold tracking-[0.25em] text-gold">{{ __('marketing.contact.direct') }}</p>
                            <ul class="mt-8 space-y-5 text-sm">
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'phone', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <div>
                                        <p class="text-xs text-navy-foreground/60">{{ __('marketing.contact.call') }}</p>
                                        <span dir="ltr">920000000</span>
                                    </div>
                                </li>
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'mail', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <div>
                                        <p class="text-xs text-navy-foreground/60">{{ __('marketing.contact.email') }}</p>
                                        <span dir="ltr">hello@mezan.sa</span>
                                    </div>
                                </li>
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'map-pin', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <span>{{ __('marketing.contact.address') }}</span>
                                </li>
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'clock', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <span>{{ __('marketing.contact.hours') }}</span>
                                </li>
                            </ul>
                        </div>
                    </aside>
                </div>
            </div>
        </section>
    </main>

    <footer class="bg-navy text-navy-foreground">
        <div class="mx-auto grid max-w-7xl gap-12 px-5 py-16 lg:grid-cols-[minmax(0,2fr)_1fr_1fr_1fr] lg:px-8">
            <div>
                @include('marketing.partials.logo', ['light' => true])
                <p class="mt-5 max-w-sm leading-7 text-navy-foreground/65">{{ __('marketing.footer.about') }}</p>
                <p class="mt-6 font-display text-gold">{{ __('marketing.footer.tagline') }}</p>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-gold">{{ __('marketing.footer.quick_links') }}</h3>
                <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                    @foreach ($navLinks as $link)
                        <li><a href="{{ $link['href'] }}" class="transition hover:text-navy-foreground">{{ $link['label'] }}</a></li>
                    @endforeach
                </ul>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-gold">{{ __('marketing.footer.product') }}</h3>
                <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                    <li><a href="{{ route('marketing.accounting-software') }}" class="transition hover:text-navy-foreground">{{ __('marketing.footer.accounting') }}</a></li>
                    <li><a href="{{ route('marketing.invoicing') }}" class="transition hover:text-navy-foreground">{{ __('marketing.footer.invoicing') }}</a></li>
                    <li><a href="{{ route('marketing.sales-and-purchases') }}" class="transition hover:text-navy-foreground">{{ __('marketing.footer.sales_purchases') }}</a></li>
                    <li><a href="{{ route('marketing.financial-reports') }}" class="transition hover:text-navy-foreground">{{ __('marketing.footer.reports') }}</a></li>
                    <li><a href="{{ route('marketing.vat-management') }}" class="transition hover:text-navy-foreground">{{ __('marketing.footer.vat') }}</a></li>
                    <li><a href="{{ route('marketing.multi-company-accounting') }}" class="transition hover:text-navy-foreground">{{ __('marketing.footer.multi') }}</a></li>
                </ul>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-gold">{{ __('marketing.footer.contact') }}</h3>
                <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                    <li dir="ltr" class="text-start">hello@mezan.sa</li>
                    <li dir="ltr" class="text-start">920000000</li>
                    <li>{{ __('marketing.contact.city') }}</li>
                </ul>
                <div class="mt-6 flex gap-2">
                    @foreach ([['linkedin', __('marketing.footer.linkedin')], ['instagram', __('marketing.footer.instagram')], ['youtube', __('marketing.footer.youtube')]] as $social)
                        <a href="#home" aria-label="{{ $social[1] }}" class="grid size-9 place-items-center rounded-lg border border-navy-foreground/15 transition hover:border-gold hover:text-gold">
                            @include('marketing.partials.icon', ['name' => $social[0], 'class' => 'size-4'])
                        </a>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="border-t border-navy-foreground/10">
            <div class="mx-auto flex max-w-7xl flex-col gap-3 px-5 py-6 text-xs text-navy-foreground/55 sm:flex-row sm:items-center sm:justify-between lg:px-8">
                <p>© {{ date('Y') }} {{ config('app.name', 'mezan') }}. {{ __('marketing.footer.rights') }}</p>
                <div class="flex gap-5">
                    <a href="#home" class="transition hover:text-navy-foreground">{{ __('marketing.footer.privacy') }}</a>
                    <a href="#home" class="transition hover:text-navy-foreground">{{ __('marketing.footer.terms') }}</a>
                </div>
            </div>
        </div>
    </footer>
</body>
</html>
