@php
    $localeQuery = [\App\Support\Locales::QUERY => app()->getLocale()];
    $shotLocale = app()->getLocale() === 'en' ? 'en' : 'ar';
    $liveShot = fn (string $name) => asset('marketing/screenshots/live/'.$shotLocale.'/'.$name.'.jpg');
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

    $faqItems = [
        ['q' => __('marketing.faq.q1'), 'a' => __('marketing.faq.a1')],
        ['q' => __('marketing.faq.q2'), 'a' => __('marketing.faq.a2')],
        ['q' => __('marketing.faq.q3'), 'a' => __('marketing.faq.a3')],
        ['q' => __('marketing.faq.q4'), 'a' => __('marketing.faq.a4')],
        ['q' => __('marketing.faq.q5'), 'a' => __('marketing.faq.a5')],
        ['q' => __('marketing.faq.q6'), 'a' => __('marketing.faq.a6')],
    ];

    $activityLabels = \App\Support\InterestRequestOptions::activityLabels();
    $teamSizeLabels = \App\Support\InterestRequestOptions::teamSizeLabels();
    $needLabels = \App\Support\InterestRequestOptions::needLabels();

    $inputClass = 'mezan-console-input h-12 w-full rounded-xl border px-4 text-sm outline-none';
    $chipClass = 'mezan-chip rounded-full border px-3 py-1.5 text-sm';

    $seo = \App\Support\Seo\MarketingPageCatalog::findBySlug('home');
    $canonical = \App\Support\Seo\MarketingPageCatalog::canonicalUrl($seo);
    $clientLogoUrls = \App\Support\Marketing\ClientLogos::urls();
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
    <link rel="preload" as="image" href="{{ asset('marketing/screenshots/live/'.$shotLocale.'/dashboard.webp') }}" type="image/webp" fetchpriority="high">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Readex+Pro:wght@160..700&display=swap" rel="stylesheet">

    @vite(['resources/css/marketing.css', 'resources/js/marketing.js'])

</head>
<body @class(['mezan-font-readex min-h-screen overflow-x-clip bg-white antialiased', 'mezan-promo-on' => ! request()->cookies->has('mezan_promo_closed')])>
    @if (trim((string) config('seo.google_tag_manager_id')) !== '')
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ config('seo.google_tag_manager_id') }}" height="0" width="0" style="display:none;visibility:hidden" title="GTM"></iframe></noscript>
    @endif
    @include('marketing.partials.site-header', ['loginUrl' => $loginUrl, 'registerUrl' => $registerUrl])

    <main>
        {{-- Hero --}}
        <section id="home" class="mezan-hero relative overflow-hidden">
            <div class="mezan-hero__bg" aria-hidden="true">
                <span class="mezan-hero__orb mezan-hero__orb--a"></span>
                <span class="mezan-hero__orb mezan-hero__orb--b"></span>
                <span class="mezan-hero__orb mezan-hero__orb--c"></span>
                <span class="mezan-hero__grid"></span>
            </div>

            <div class="relative mx-auto max-w-5xl px-5 text-center lg:px-8">
                <p class="mezan-hero__badge mezan-hero__in">
                    <span class="mezan-hero__badge-chip"><i aria-hidden="true"></i>{{ __('marketing.hero.badge_chip') }}</span>
                    <span class="mezan-hero__badge-text">{{ __('marketing.hero.badge_text') }}</span>
                </p>

                <h1 class="mezan-hero__title mezan-hero__in" style="--d: 120ms">
                    <span class="block">{{ __('marketing.hero.title_line1') }}</span>
                    <span class="mezan-hero__shine block">{{ __('marketing.hero.title_line2') }}</span>
                </h1>

                <p class="mezan-hero__lede mezan-hero__in" style="--d: 240ms">{{ __('marketing.hero.lede') }}</p>

                <div class="mezan-hero__ctas mezan-hero__in" style="--d: 360ms">
                    <a href="{{ $registerUrl }}" data-mezan-cta="hero_request_account" class="mezan-hero__btn mezan-hero__btn--primary group">
                        <span>{{ __('marketing.hero.cta_primary') }}</span>
                        @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => $ctaArrowMotion])
                    </a>
                    <a href="#contact" data-mezan-cta="hero_talk_to_team" class="mezan-hero__btn mezan-hero__btn--ghost">{{ __('marketing.hero.cta_secondary') }}</a>
                </div>

                <ul class="mezan-hero__checks mezan-hero__in" style="--d: 480ms">
                    @foreach (['check_cloud', 'check_arabic', 'check_vat', 'check_reports'] as $check)
                        <li>
                            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            {{ __('marketing.hero.'.$check) }}
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="mezan-hero__stage mezan-hero__in relative mx-auto max-w-6xl px-5 lg:px-8" style="--d: 600ms">
                <div class="mezan-hero__glow" aria-hidden="true"></div>

                <div class="mezan-hero__browser">
                    <div class="mezan-hero__browser-bar" dir="ltr">
                        <span class="mezan-hero__dots" aria-hidden="true"><i></i><i></i><i></i></span>
                        <span class="mezan-hero__url">app.mezan.sa/dashboard</span>
                        <span class="mezan-hero__dots invisible" aria-hidden="true"><i></i><i></i><i></i></span>
                    </div>
                    <div class="mezan-hero__screen">
                        <img
                            src="{{ asset('marketing/screenshots/live/'.$shotLocale.'/dashboard.webp') }}"
                            alt="{{ __('marketing.features.alt_dashboard') }}"
                            width="1120"
                            height="747"
                            fetchpriority="high"
                            decoding="async"
                        >
                        <span class="mezan-hero__scan" aria-hidden="true"></span>
                    </div>
                </div>

                <div class="mezan-hero__float mezan-hero__float--tl" aria-hidden="true">
                    <span class="mezan-hero__float-icon is-emerald">
                        <svg viewBox="0 0 16 16"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                    <span><b>{{ __('marketing.hero.float_posted_title') }}</b><small>{{ __('marketing.hero.float_posted_sub') }}</small></span>
                </div>

                <div class="mezan-hero__float mezan-hero__float--tr" aria-hidden="true">
                    <span class="mezan-hero__float-icon is-ink">
                        @include('marketing.partials.icon', ['name' => 'percent', 'class' => 'size-4'])
                    </span>
                    <span><b>{{ __('marketing.hero.float_vat_title') }}</b><small>{{ __('marketing.hero.float_vat_sub') }}</small></span>
                </div>

                <div class="mezan-hero__float mezan-hero__float--ml" aria-hidden="true">
                    <span class="mezan-hero__float-icon is-gold">
                        @include('marketing.partials.icon', ['name' => 'trending-up', 'class' => 'size-4'])
                    </span>
                    <span><b>{{ __('marketing.hero.float_cash_title') }}</b><small><em dir="ltr">+18.4%</em> {{ __('marketing.hero.float_cash_sub') }}</small></span>
                </div>

                <div class="mezan-hero__float mezan-hero__float--br" aria-hidden="true">
                    <span class="mezan-hero__float-icon is-mint">
                        @include('marketing.partials.icon', ['name' => 'receipt', 'class' => 'size-4'])
                    </span>
                    <span><b>{{ __('marketing.hero.float_paid_title') }}</b><small>{{ __('marketing.hero.float_paid_sub') }}</small></span>
                </div>
            </div>
        </section>

        {{-- Client logos strip --}}
        @if (count($clientLogoUrls) > 0)
            @php
                $repeatCount = max(1, (int) ceil(8 / count($clientLogoUrls)));
                $marqueeLogos = [];
                for ($r = 0; $r < $repeatCount; $r++) {
                    foreach ($clientLogoUrls as $url) {
                        $marqueeLogos[] = $url;
                    }
                }
            @endphp
            <section class="mezan-clients" aria-label="{{ __('marketing.clients.title') }}">
                <div class="mx-auto max-w-7xl px-5 lg:px-8">
                    <p class="mezan-clients__title">{{ __('marketing.clients.title') }}</p>
                </div>
                <div class="mezan-clients__viewport" dir="ltr">
                    <div class="mezan-clients__track">
                        @for ($g = 0; $g < 2; $g++)
                            <div class="mezan-clients__group" @if ($g === 1) aria-hidden="true" @endif>
                                @foreach ($marqueeLogos as $logoUrl)
                                    <span class="mezan-clients__item">
                                        <img src="{{ $logoUrl }}" alt="" loading="lazy" decoding="async">
                                    </span>
                                @endforeach
                            </div>
                        @endfor
                    </div>
                </div>
            </section>
        @elseif (auth()->user()?->site_admin)
            <section class="mezan-clients" aria-label="{{ __('marketing.clients.title') }}">
                <div class="mx-auto max-w-7xl px-5 lg:px-8">
                    <p class="mezan-clients__title">{{ __('marketing.clients.title') }}</p>
                    <div class="mezan-clients__empty">
                        <div class="mezan-clients__placeholders" aria-hidden="true">
                            @for ($i = 0; $i < 6; $i++)
                                <span></span>
                            @endfor
                        </div>
                        <p>{{ __('marketing.clients.admin_empty') }}</p>
                        <a href="{{ route('site-management.edit') }}">{{ __('marketing.clients.admin_cta') }}</a>
                    </div>
                </div>
            </section>
        @endif

        {{-- Pain points --}}
        <section id="pains" class="mezan-pains scroll-mt-28 py-16 lg:py-20">
            <div class="mezan-pains__grid mx-auto px-5 lg:px-8">
                <div class="mezan-reveal" data-mezan-reveal>
                    <p class="mezan-pains__eyebrow"><i aria-hidden="true"></i>{{ __('marketing.pains.eyebrow') }}</p>
                    <h2 class="mezan-pains__title">{{ __('marketing.pains.title') }}</h2>

                    <ul class="mezan-pains__list">
                        @foreach ([
                            ['icon' => 'layout-grid', 'n' => 1],
                            ['icon' => 'clock', 'n' => 2],
                            ['icon' => 'coins', 'n' => 3],
                        ] as $pain)
                            <li class="mezan-pains__item">
                                <span class="mezan-pains__icon">
                                    @include('marketing.partials.icon', ['name' => $pain['icon'], 'class' => 'size-5'])
                                </span>
                                <div class="min-w-0">
                                    <h3>{{ __('marketing.pains.p'.$pain['n'].'_title') }}</h3>
                                    <p>{{ __('marketing.pains.p'.$pain['n'].'_desc') }}</p>
                                    <span class="mezan-pains__fix">
                                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                        <b>{{ __('marketing.pains.fix_prefix') }}</b> {{ __('marketing.pains.p'.$pain['n'].'_fix') }}
                                    </span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>

                <div class="mezan-pains__visual mezan-reveal" data-mezan-reveal data-delay="120">
                    <div class="mezan-pains__photo">
                        <img
                            src="{{ asset('marketing/home/pain-placeholder.webp') }}"
                            alt="{{ __('marketing.pains.image_alt') }}"
                            width="560"
                            height="560"
                            loading="lazy"
                            decoding="async"
                        >
                    </div>

                    <div class="mezan-pains__card mezan-pains__card--fix" aria-hidden="true">
                        <small>{{ __('marketing.pains.card_fix_label') }}</small>
                        <b>{{ __('marketing.pains.card_fix_title') }}</b>
                        <span class="mezan-pains__bar"><i></i></span>
                    </div>
                </div>
            </div>
        </section>

        {{-- Fatin AI accountant --}}
        <section id="fatin" class="mezan-fatin scroll-mt-28 py-16 lg:py-20">
            <div class="mx-auto max-w-[1000px] px-5 lg:px-8">
                <div class="mezan-reveal text-center" data-mezan-reveal>
                    <p class="mezan-fatin__badge">
                        <span class="mezan-fatin__badge-icon" aria-hidden="true">
                            <svg viewBox="0 0 16 16"><path d="M8 1.5l1.6 3.9 3.9 1.6-3.9 1.6L8 12.5 6.4 8.6 2.5 7l3.9-1.6z" fill="currentColor"/></svg>
                        </span>
                        {{ __('marketing.fatin.badge') }}
                    </p>
                    <h2 class="mezan-fatin__title">
                        {{ __('marketing.fatin.title_before') }}
                        <span class="mezan-fatin__name">{{ __('marketing.fatin.title_name') }}</span>
                    </h2>
                </div>

                <div class="mezan-fatin__grid">
                    {{-- Chat card --}}
                    <article class="mezan-fatin__card mezan-fatin__card--light mezan-reveal" data-mezan-reveal>
                        <span class="mezan-fatin__status"><i aria-hidden="true"></i>{{ __('marketing.fatin.chat_status') }}</span>
                        <h3>{{ __('marketing.fatin.chat_title') }}</h3>
                        <p>{{ __('marketing.fatin.chat_desc') }}</p>

                        <div class="mezan-fatin__chat" aria-hidden="true">
                            <div class="mezan-fatin__msg mezan-fatin__msg--user">{{ __('marketing.fatin.chat_user') }}</div>
                            <div class="mezan-fatin__reply">
                                <div class="mezan-fatin__typing"><i></i><i></i><i></i></div>
                                <div class="mezan-fatin__msg mezan-fatin__msg--bot">
                                    <span class="mezan-fatin__bot-name">
                                        <span class="mezan-fatin__avatar">{{ mb_substr(__('marketing.fatin.chat_bot_name'), 0, 1) }}</span>
                                        {{ __('marketing.fatin.chat_bot_name') }}
                                    </span>
                                    {{ __('marketing.fatin.chat_bot') }}
                                </div>
                            </div>
                            <div class="mezan-fatin__input">
                                <span>{{ __('marketing.fatin.chat_input') }}</span>
                                <span class="mezan-fatin__send">
                                    @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])
                                </span>
                            </div>
                        </div>

                        <div class="mezan-fatin__prompts" aria-hidden="true">
                            @foreach (['prompt_1', 'prompt_2', 'prompt_3'] as $prompt)
                                <span>{{ __('marketing.fatin.'.$prompt) }}</span>
                            @endforeach
                        </div>
                    </article>

                    {{-- Setup card --}}
                    <article class="mezan-fatin__card mezan-fatin__card--dark mezan-reveal" data-mezan-reveal data-delay="120">
                        <h3>{{ __('marketing.fatin.setup_title') }}</h3>
                        <p>{{ __('marketing.fatin.setup_desc') }}</p>

                        <div class="mezan-fatin__panel" aria-hidden="true">
                            <div class="mezan-fatin__file">
                                <span class="mezan-fatin__file-icon">
                                    @include('marketing.partials.icon', ['name' => 'file-text', 'class' => 'size-4'])
                                </span>
                                <span class="min-w-0">
                                    <b dir="auto">{{ __('marketing.fatin.setup_file') }}</b>
                                    <small>{{ __('marketing.fatin.setup_reading') }}<em><i>.</i><i>.</i><i>.</i></em></small>
                                </span>
                            </div>
                            <span class="mezan-fatin__scan"><i></i></span>

                            <ul class="mezan-fatin__fields">
                                @foreach (['setup_f1', 'setup_f2', 'setup_f3', 'setup_f4'] as $i => $field)
                                    <li style="--i: {{ $i }}" @class(['is-pending' => $i === 3])>
                                        <span class="mezan-fatin__tick">
                                            <svg viewBox="0 0 16 16"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                        </span>
                                        {{ __('marketing.fatin.'.$field) }}
                                    </li>
                                @endforeach
                            </ul>

                            <div class="mezan-fatin__progress">
                                <span>{{ __('marketing.fatin.setup_progress') }}</span>
                                <b dir="ltr">75%</b>
                            </div>
                            <span class="mezan-fatin__bar"><i></i></span>
                        </div>
                    </article>
                </div>

                <ul class="mezan-fatin__pills mezan-reveal" data-mezan-reveal>
                    @foreach ([
                        ['icon' => 'shield-check', 'key' => 'pill_1'],
                        ['icon' => 'file-text', 'key' => 'pill_2'],
                        ['icon' => 'clock', 'key' => 'pill_3'],
                        ['icon' => 'languages', 'key' => 'pill_4'],
                    ] as $pill)
                        <li>
                            @include('marketing.partials.icon', ['name' => $pill['icon'], 'class' => 'size-4'])
                            {{ __('marketing.fatin.'.$pill['key']) }}
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>

        {{-- Product suite --}}
        @php
            $suiteRoute = fn (string $name) => route($name, $localeQuery);
            $suiteCheck = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        @endphp
        <section id="products" class="mezan-suite scroll-mt-28 py-16 lg:py-20">
            <div class="mx-auto max-w-[1120px] px-5 lg:px-8">
                <div class="mezan-reveal mx-auto max-w-2xl text-center" data-mezan-reveal>
                    <p class="mezan-suite__badge">{{ __('marketing.suite.badge') }}</p>
                    <h2 class="mezan-suite__title">{{ __('marketing.suite.title') }}</h2>
                    <p class="mezan-suite__lede">{{ __('marketing.suite.lede') }}</p>
                </div>

                <div class="mezan-suite__grid">
                    {{-- Accounting (featured) --}}
                    <article class="mezan-suite__card mezan-suite__card--feature">
                        <span class="mezan-suite__icon is-glass">@include('marketing.partials.icon', ['name' => 'book-open', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.acc_title') }} <span class="mezan-suite__tag is-gold">{{ __('marketing.suite.popular') }}</span></h3>
                        <p>{{ __('marketing.suite.acc_desc') }}</p>
                        <div class="mezan-suite__chips">
                            @foreach (['acc_chip_1', 'acc_chip_2', 'acc_chip_3'] as $chip)
                                <span>{{ __('marketing.suite.'.$chip) }}</span>
                            @endforeach
                        </div>

                        <div class="mezan-suite__chart" aria-hidden="true">
                            @foreach ([34, 52, 44, 68, 60, 82, 74] as $i => $h)
                                <i style="--h: {{ $h }}%; --i: {{ $i }}"></i>
                            @endforeach
                            <svg viewBox="0 0 100 40" preserveAspectRatio="none">
                                <polyline points="4,32 18,26 32,28 46,18 60,20 74,10 96,6" fill="none" stroke="#fff" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                            </svg>
                        </div>

                        <ul class="mezan-suite__rows" aria-hidden="true">
                            @foreach ([['acc_row_1', 'is-paid'], ['acc_row_2', 'is-posted'], ['acc_row_3', 'is-updated']] as $row)
                                <li>
                                    <span><i></i>{{ __('marketing.suite.'.$row[0]) }}</span>
                                    <b class="{{ $row[1] }}">{{ __('marketing.suite.'.$row[0].'_status') }}</b>
                                </li>
                            @endforeach
                        </ul>

                        <div class="mezan-suite__duo">
                            <a href="{{ $suiteRoute('marketing.accounting-software') }}">{{ __('marketing.suite.acc_owners') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                            <a href="{{ $suiteRoute('marketing.financial-reports') }}">{{ __('marketing.suite.acc_accountants') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                        </div>
                    </article>

                    {{-- Fatin AI --}}
                    <article class="mezan-suite__card mezan-suite__card--ai">
                        <div class="mezan-suite__ai-copy">
                            <span class="mezan-suite__icon is-sparkle">
                                <svg viewBox="0 0 16 16" class="size-5" aria-hidden="true"><path d="M8 1.5l1.6 3.9 3.9 1.6-3.9 1.6L8 12.5 6.4 8.6 2.5 7l3.9-1.6z" fill="currentColor"/></svg>
                            </span>
                            <p class="mezan-suite__ai-label">{{ __('marketing.suite.ai_label') }} <span class="mezan-suite__tag">{{ __('marketing.suite.new') }}</span></p>
                            <h3>{{ __('marketing.suite.ai_title') }}</h3>
                            <p>{{ __('marketing.suite.ai_desc') }}</p>
                            <ul class="mezan-suite__ai-checks">
                                @foreach (['ai_check_1', 'ai_check_2', 'ai_check_3'] as $check)
                                    <li>{!! $suiteCheck !!}{{ __('marketing.suite.'.$check) }}</li>
                                @endforeach
                            </ul>
                            <a href="#register" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                        </div>
                        <div class="mezan-suite__bot" aria-hidden="true">
                            <span class="mezan-suite__bot-face">
                                <i class="mezan-suite__bot-eye"></i><i class="mezan-suite__bot-eye"></i>
                                <b>{{ mb_substr(__('marketing.fatin.chat_bot_name'), 0, 1) }}</b>
                            </span>
                            <span class="mezan-suite__bot-spark s1"></span>
                            <span class="mezan-suite__bot-spark s2"></span>
                            <span class="mezan-suite__bot-sheet">
                                <i></i><i></i><i></i>
                            </span>
                        </div>
                    </article>

                    {{-- POS --}}
                    <article class="mezan-suite__card">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'credit-card', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.pos_title') }}</h3>
                        <p>{{ __('marketing.suite.pos_desc') }}</p>
                        <div class="mezan-suite__receipt" aria-hidden="true">
                            <div><b>{{ __('marketing.suite.pos_receipt') }}</b><span class="mezan-suite__ok">{!! $suiteCheck !!}</span></div>
                            <i></i><i></i><i class="short"></i>
                        </div>
                        <a href="{{ route('campaigns.show', ['campaign' => 'pos'] + $localeQuery) }}" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>

                    {{-- Inventory --}}
                    <article class="mezan-suite__card">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'shopping-bag', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.inv_title') }}</h3>
                        <p>{{ __('marketing.suite.inv_desc') }}</p>
                        <div class="mezan-suite__stock" aria-hidden="true">
                            <div><span>{{ __('marketing.suite.inv_item_1') }}</span><b dir="ltr">248</b></div>
                            <i style="--w: 78%"></i>
                            <div><span>{{ __('marketing.suite.inv_item_2') }}</span><b class="is-low">{{ __('marketing.suite.inv_low') }}</b></div>
                            <i class="is-low" style="--w: 18%"></i>
                        </div>
                        <a href="#register" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>

                    {{-- HR & payroll --}}
                    <article class="mezan-suite__card">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'workflow', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.hr_title') }}</h3>
                        <p>{{ __('marketing.suite.hr_desc') }}</p>
                        <div class="mezan-suite__sliders" aria-hidden="true">
                            <i style="--w: 72%"></i><i style="--w: 48%"></i><i style="--w: 86%"></i>
                        </div>
                        <a href="#register" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>

                    {{-- Sales & purchases --}}
                    <article class="mezan-suite__card">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'shopping-cart', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.sales_title') }}</h3>
                        <p>{{ __('marketing.suite.sales_desc') }}</p>
                        <div class="mezan-suite__pipe" aria-hidden="true">
                            <span>{{ __('marketing.suite.sales_step_1') }}</span>
                            <span>{{ __('marketing.suite.sales_step_2') }}</span>
                            <span class="is-active">{{ __('marketing.suite.sales_step_3') }}</span>
                            <i></i>
                        </div>
                        <a href="{{ $suiteRoute('marketing.sales-and-purchases') }}" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>

                    {{-- Multi-company --}}
                    <article class="mezan-suite__card">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'building', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.multi_title') }}</h3>
                        <p>{{ __('marketing.suite.multi_desc') }}</p>
                        <div class="mezan-suite__tiles" aria-hidden="true">
                            @for ($t = 0; $t < 12; $t++)
                                <i style="--i: {{ $t }}"></i>
                            @endfor
                        </div>
                        <a href="{{ $suiteRoute('marketing.multi-company-accounting') }}" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>

                    {{-- VAT --}}
                    <article class="mezan-suite__card">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'percent', 'class' => 'size-5'])</span>
                        <h3>{{ __('marketing.suite.vat_title') }}</h3>
                        <p>{{ __('marketing.suite.vat_desc') }}</p>
                        <div class="mezan-suite__vat" aria-hidden="true">
                            <div><span>{{ __('marketing.suite.vat_out') }}</span><b dir="ltr">18,450</b></div>
                            <div><span>{{ __('marketing.suite.vat_in') }}</span><b dir="ltr">6,120</b></div>
                            <div class="is-net"><span>{{ __('marketing.suite.vat_net') }}</span><b dir="ltr">12,330</b></div>
                        </div>
                        <a href="{{ $suiteRoute('marketing.vat-management') }}" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>

                    {{-- Services strip --}}
                    <article class="mezan-suite__card mezan-suite__card--strip">
                        <span class="mezan-suite__icon">@include('marketing.partials.icon', ['name' => 'layout-grid', 'class' => 'size-5'])</span>
                        <div class="min-w-0 flex-1">
                            <h3>{{ __('marketing.suite.svc_title') }}</h3>
                            <p>{{ __('marketing.suite.svc_desc') }}</p>
                        </div>
                        <ul class="mezan-suite__svc">
                            @foreach (['svc_1', 'svc_2', 'svc_3'] as $svc)
                                <li><span class="mezan-suite__ok">{!! $suiteCheck !!}</span>{{ __('marketing.suite.'.$svc) }}</li>
                            @endforeach
                        </ul>
                        <a href="#register" class="mezan-suite__more">{{ __('marketing.suite.learn') }} @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])</a>
                    </article>
                </div>
            </div>
        </section>

        {{-- Sectors --}}
        @php
            $sectorCards = [
                ['key' => 'retail', 'icon' => 'shopping-cart'],
                ['key' => 'travel', 'icon' => 'map-pin'],
                ['key' => 'construction', 'icon' => 'building'],
                ['key' => 'rental', 'icon' => 'key'],
                ['key' => 'education', 'icon' => 'book-open'],
                ['key' => 'food', 'icon' => 'shopping-bag'],
                ['key' => 'manufacturing', 'icon' => 'bar-chart'],
                ['key' => 'services', 'icon' => 'settings'],
            ];
        @endphp
        <section id="sectors" class="mezan-sectors scroll-mt-28 py-16 lg:py-20">
            <div class="mx-auto max-w-[1120px] px-5 lg:px-8">
                <div class="mezan-reveal mx-auto max-w-2xl text-center" data-mezan-reveal>
                    <p class="mezan-sectors__badge">
                        <span class="mezan-sectors__badge-chip">{{ __('marketing.sectors.badge_chip') }}</span>
                        <span>{{ __('marketing.sectors.badge_text') }}</span>
                    </p>
                    <h2 class="mezan-sectors__title">
                        {{ __('marketing.sectors.title_before') }}
                        <span class="mezan-sectors__accent">{{ __('marketing.sectors.title_accent') }}</span>
                    </h2>
                    <p class="mezan-sectors__lede">{{ __('marketing.sectors.lede') }}</p>
                </div>

                <div class="mezan-sectors__grid">
                    @foreach ($sectorCards as $sector)
                        <a href="{{ $registerUrl }}" class="mezan-sectors__card group">
                            <img
                                src="{{ asset('marketing/sectors/'.$sector['key'].'.webp') }}"
                                alt="{{ __('marketing.sectors.'.$sector['key'].'_title') }}"
                                width="520"
                                height="347"
                                loading="lazy"
                                decoding="async"
                            >
                            <span class="mezan-sectors__arrow" aria-hidden="true">
                                @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-3.5'])
                            </span>
                            <div class="mezan-sectors__body">
                                <span class="mezan-sectors__icon" aria-hidden="true">
                                    @include('marketing.partials.icon', ['name' => $sector['icon'], 'class' => 'size-4'])
                                </span>
                                <h3>{{ __('marketing.sectors.'.$sector['key'].'_title') }}</h3>
                                <p>{{ __('marketing.sectors.'.$sector['key'].'_desc') }}</p>
                            </div>
                        </a>
                    @endforeach
                </div>

                <div class="mt-9 text-center">
                    <a href="{{ $registerUrl }}" class="mezan-sectors__cta group">
                        <span>{{ __('marketing.sectors.cta') }}</span>
                        @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => $ctaArrowMotion])
                    </a>
                </div>
            </div>
        </section>

        {{-- Social proof: stats + testimonials --}}
        <section id="proof" class="mezan-proof scroll-mt-28 py-16 lg:py-20">
            <div class="mx-auto max-w-[1000px] px-5 lg:px-8">
                <div class="mezan-reveal text-center" data-mezan-reveal>
                    <p class="mezan-proof__badge">
                        <span class="mezan-proof__badge-check" aria-hidden="true">
                            <svg viewBox="0 0 16 16"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                        {{ __('marketing.proof.badge') }}
                    </p>
                    <h2 class="mezan-proof__title">
                        {{ __('marketing.proof.title_before') }}
                        <span class="mezan-proof__accent">{{ __('marketing.proof.title_accent') }}</span>
                    </h2>
                    <p class="mezan-proof__lede">{{ __('marketing.proof.lede') }}</p>
                </div>

                <div class="mezan-proof__grid">
                    <div class="mezan-proof__stats mezan-reveal" data-mezan-reveal>
                        @foreach ([0, 1, 2, 3] as $i)
                            <div class="mezan-proof__stat">
                                <b dir="ltr">{{ __('marketing.proof.stat_'.$i.'_value') }}</b>
                                <span>{{ __('marketing.proof.stat_'.$i.'_label') }}</span>
                            </div>
                        @endforeach
                    </div>

                    <div class="mezan-proof__quotes mezan-reveal" data-mezan-reveal data-delay="120">
                        <div class="mezan-proof__stage">
                            @foreach ([0, 1, 2] as $i)
                                <figure class="mezan-proof__quote" style="--i: {{ $i }}">
                                    <span class="mezan-proof__mark" aria-hidden="true">&ldquo;</span>
                                    <blockquote>{{ __('marketing.proof.quote_'.$i) }}</blockquote>
                                    <figcaption>
                                        <span class="mezan-proof__avatar" aria-hidden="true">{{ mb_substr(__('marketing.proof.quote_'.$i.'_name'), 0, 1) }}</span>
                                        <span class="min-w-0">
                                            <b>{{ __('marketing.proof.quote_'.$i.'_name') }}</b>
                                            <small>{{ __('marketing.proof.quote_'.$i.'_role') }}</small>
                                        </span>
                                    </figcaption>
                                </figure>
                            @endforeach
                        </div>
                        <div class="mezan-proof__dots" aria-hidden="true">
                            @foreach ([0, 1, 2] as $i)
                                <i style="--i: {{ $i }}"></i>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- FAQ --}}
        <section id="faq" class="mezan-faq scroll-mt-28 py-16 lg:py-20">
            <div class="mx-auto max-w-[760px] px-5 lg:px-8">
                <div class="mezan-reveal text-center" data-mezan-reveal>
                    <p class="mezan-faq__badge">
                        <span class="mezan-faq__badge-check" aria-hidden="true">
                            <svg viewBox="0 0 16 16"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                        {{ __('marketing.faq.eyebrow') }}
                    </p>
                    <h2 class="mezan-faq__title">
                        {{ __('marketing.faq.title_before') }}
                        <span class="mezan-faq__accent">{{ __('marketing.faq.title_accent') }}</span>
                    </h2>
                    <p class="mezan-faq__lede">{{ __('marketing.faq.lede') }}</p>
                </div>

                <div class="mezan-faq__list mezan-reveal" data-mezan-reveal>
                    @foreach ($faqItems as $item)
                        <details class="mezan-faq__item">
                            <summary>
                                <span>{{ $item['q'] }}</span>
                                <span class="mezan-faq__plus" aria-hidden="true">+</span>
                            </summary>
                            <p>{{ $item['a'] }}</p>
                        </details>
                    @endforeach
                </div>

                <p class="mezan-faq__footer">
                    {{ __('marketing.faq.footer') }}
                    <a href="#contact">{{ __('marketing.faq.footer_link') }}</a>
                    <span aria-hidden="true">·</span>
                    {{ __('marketing.faq.footer_note') }}
                </p>
            </div>
        </section>

        {{-- Banner CTA --}}
        <section class="mezan-banner-cta py-12 lg:py-16">
            <div class="mx-auto max-w-[960px] px-5 lg:px-8">
                <div class="mezan-banner-cta__box mezan-reveal" data-mezan-reveal>
                    <h2>{{ __('marketing.banner_cta.title') }}</h2>
                    <p class="mezan-banner-cta__lede">{{ __('marketing.banner_cta.lede') }}</p>
                    <div class="mezan-banner-cta__actions">
                        <a href="{{ $registerUrl }}" class="mezan-banner-cta__btn mezan-banner-cta__btn--primary">{{ __('marketing.banner_cta.primary') }}</a>
                        <a href="#contact" class="mezan-banner-cta__btn mezan-banner-cta__btn--ghost">{{ __('marketing.banner_cta.secondary') }}</a>
                    </div>
                    <p class="mezan-banner-cta__meta">
                        <span>{{ __('marketing.banner_cta.meta_1') }}</span>
                        <i aria-hidden="true">•</i>
                        <span>{{ __('marketing.banner_cta.meta_2') }}</span>
                        <i aria-hidden="true">•</i>
                        <span>{{ __('marketing.banner_cta.meta_3') }}</span>
                    </p>
                </div>
            </div>
        </section>
    </main>

    <div class="mezan-mobile-cta" data-mezan-mobile-cta>
        <a href="{{ $registerUrl }}" data-mezan-cta="mobile_sticky" class="mezan-mobile-cta__btn">
            <span>{{ __('marketing.banner_cta.primary') }}</span>
            @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-4'])
        </a>
        <p class="mezan-mobile-cta__note">{{ __('marketing.banner_cta.meta_1') }} · {{ __('marketing.banner_cta.meta_2') }}</p>
    </div>

    @include('marketing.partials.site-footer', ['showFooterCta' => false])
</body>
</html>
