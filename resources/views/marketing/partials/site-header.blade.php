@php
    $rtl = \App\Support\Locales::isRtl();
    $localeQuery = [\App\Support\Locales::QUERY => app()->getLocale()];
    $isHome = request()->routeIs('home');
    $homeUrl = route('home', $localeQuery);
    $anchor = fn (string $hash) => $isHome ? $hash : $homeUrl.$hash;

    $showPromo = ($showPromo ?? true) && ! request()->cookies->has('mezan_promo_closed');
    $promoEndsAt = now('Asia/Riyadh')->endOfYear();
    $promoLeft = max(0, now()->diffInSeconds($promoEndsAt, false));
    $promoParts = [
        'days' => intdiv((int) $promoLeft, 86400),
        'hours' => intdiv((int) $promoLeft % 86400, 3600),
        'minutes' => intdiv((int) $promoLeft % 3600, 60),
    ];

    $products = [
        ['key' => 'accounting', 'route' => 'marketing.accounting-software', 'icon' => 'book-open'],
        ['key' => 'invoicing', 'route' => 'marketing.invoicing', 'icon' => 'receipt'],
        ['key' => 'sales', 'route' => 'marketing.sales-and-purchases', 'icon' => 'shopping-cart'],
        ['key' => 'vat', 'route' => 'marketing.vat-management', 'icon' => 'percent'],
        ['key' => 'reports', 'route' => 'marketing.financial-reports', 'icon' => 'bar-chart'],
        ['key' => 'multi_company', 'route' => 'marketing.multi-company-accounting', 'icon' => 'building'],
    ];

    $links = [
        ['href' => $anchor('#fatin'), 'label' => __('marketing.nav.fatin')],
        ['href' => $anchor('#products'), 'label' => __('marketing.nav.products')],
        ['href' => $anchor('#sectors'), 'label' => __('marketing.nav.sectors')],
        ['href' => $anchor('#proof'), 'label' => __('marketing.nav.proof')],
        ['href' => $anchor('#faq'), 'label' => __('marketing.nav.faq')],
        ['href' => route('marketing.about', $localeQuery), 'label' => __('marketing.nav.about')],
    ];

    $languages = collect(\App\Support\Locales::options())->except(['fr'])->all();
    $currentLocale = app()->getLocale();
    $rowChevron = $rtl ? 'chevron-left' : 'chevron-right';
    $countries = [
        ['code' => 'sa', 'label' => __('marketing.header.countries.sa'), 'available' => true],
        ['code' => 'jo', 'label' => __('marketing.header.countries.jo'), 'available' => true],
        ['code' => 'ae', 'label' => __('marketing.header.countries.ae'), 'available' => false],
        ['code' => 'eg', 'label' => __('marketing.header.countries.eg'), 'available' => false],
    ];
@endphp

<header data-mezan-nav data-scrolled="false" class="mezan-qnav-shell fixed inset-x-0 top-0 z-50">
    @if ($showPromo)
        <div data-mezan-promo class="mezan-promo">
            <div class="mezan-promo__ring">
                <a href="{{ $registerUrl }}" data-mezan-cta="promo_bar" class="mezan-promo__in">
                    <span class="mezan-promo__live"><i aria-hidden="true"></i><b>{{ __('marketing.promo.live') }}</b></span>
                    <span class="mezan-promo__text">
                        <b>{{ __('marketing.promo.title') }}</b>
                        <small>{{ __('marketing.promo.subtitle') }}</small>
                    </span>
                    <span class="mezan-promo__cd" data-mezan-countdown data-ends="{{ $promoEndsAt->toIso8601String() }}" dir="{{ \App\Support\Locales::dir() }}">
                        @foreach ($promoParts as $unit => $value)
                            <span><em data-unit="{{ $unit }}">{{ $value }}</em><small>{{ __('marketing.promo.'.$unit) }}</small></span>
                        @endforeach
                    </span>
                    <span class="mezan-promo__cta">{{ __('marketing.promo.cta') }} {{ $rtl ? '←' : '→' }}</span>
                </a>
                <button type="button" data-mezan-promo-close class="mezan-promo__x" aria-label="{{ __('marketing.promo.close') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>
        </div>
    @endif

    <div class="mezan-qnav">
        <nav class="mezan-qnav__bar" aria-label="{{ __('marketing.nav_main') }}">
            <a href="{{ $isHome ? '#home' : $homeUrl }}" aria-label="{{ __('marketing.brand_home') }}" class="mezan-qnav__logo">
                <x-brand-wordmark class="mezan-qnav__wordmark" />
            </a>

            <ul class="mezan-qnav__menu">
                <li class="mezan-qnav__item mezan-qnav__item--menu">
                    <button type="button" class="mezan-qnav__link" aria-haspopup="true">
                        {{ __('marketing.header.products') }}
                        @include('marketing.partials.icon', ['name' => 'chevron-down', 'class' => 'mezan-qnav__chev size-3'])
                    </button>
                    <div class="mezan-qnav__mini">
                        @foreach ($products as $product)
                            <a href="{{ route($product['route'], $localeQuery) }}" class="mezan-qnav__row">
                                <span>
                                    <span class="mezan-qnav__row-name">
                                        @include('marketing.partials.icon', ['name' => $product['icon'], 'class' => 'size-4'])
                                        {{ __('marketing.header.products_menu.'.$product['key'].'.name') }}
                                    </span>
                                    <span class="mezan-qnav__row-sub">{{ __('marketing.header.products_menu.'.$product['key'].'.sub') }}</span>
                                </span>
                                @include('marketing.partials.icon', ['name' => $rowChevron, 'class' => 'size-4 shrink-0'])
                            </a>
                        @endforeach
                    </div>
                </li>
                @foreach ($links as $link)
                    <li class="mezan-qnav__item">
                        <a href="{{ $link['href'] }}" class="mezan-qnav__link mezan-qnav__link--plain">{{ $link['label'] }}</a>
                    </li>
                @endforeach
            </ul>

            <div class="mezan-qnav__actions">
                <div class="mezan-qnav__item mezan-qnav__item--region" data-mezan-region data-open="false">
                    <button
                        type="button"
                        class="mezan-qnav__region"
                        data-mezan-region-toggle
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-label="{{ __('marketing.header.select_country') }}"
                    >
                        <span data-mezan-region-flag>@include('marketing.partials.flag-sa')</span>
                        <span data-mezan-region-label>{{ __('marketing.header.region') }}</span>
                        @include('marketing.partials.icon', ['name' => 'chevron-down', 'class' => 'mezan-qnav__chev size-3.5'])
                    </button>
                    <div class="mezan-qnav__mini mezan-qnav__mini--region" data-mezan-region-menu role="menu">
                        <p class="mezan-qnav__mini-title">{{ __('marketing.header.select_country') }}</p>
                        <div class="mezan-qnav__countries">
                            @foreach ($countries as $country)
                                <button
                                    type="button"
                                    data-region-option="{{ $country['code'] }}"
                                    data-region-label="{{ $country['label'] }}"
                                    @class([
                                        'mezan-qnav__country',
                                        'is-active' => $country['code'] === 'sa',
                                        'is-soon' => ! $country['available'],
                                    ])
                                    @if (! $country['available']) disabled @endif
                                    @if ($country['code'] === 'sa') aria-pressed="true" @else aria-pressed="false" @endif
                                >
                                    <span class="mezan-qnav__country-main">
                                        @if ($country['code'] === 'sa')
                                            @include('marketing.partials.flag-sa')
                                        @elseif ($country['code'] === 'jo')
                                            <svg class="mezan-flag" viewBox="0 0 24 16" width="24" height="16" aria-hidden="true">
                                                <rect width="24" height="5.33" fill="#000"/>
                                                <rect y="5.33" width="24" height="5.34" fill="#fff"/>
                                                <rect y="10.67" width="24" height="5.33" fill="#007A3D"/>
                                                <polygon points="0,0 10.5,8 0,16" fill="#CE1126"/>
                                                <circle cx="3.6" cy="8" r="1.1" fill="#fff"/>
                                            </svg>
                                        @elseif ($country['code'] === 'ae')
                                            <svg class="mezan-flag" viewBox="0 0 24 16" width="24" height="16" aria-hidden="true">
                                                <rect width="24" height="5.33" fill="#00732F"/>
                                                <rect y="5.33" width="24" height="5.34" fill="#fff"/>
                                                <rect y="10.67" width="24" height="5.33" fill="#000"/>
                                                <rect width="6.5" height="16" fill="#FF0000"/>
                                            </svg>
                                        @elseif ($country['code'] === 'eg')
                                            <svg class="mezan-flag" viewBox="0 0 24 16" width="24" height="16" aria-hidden="true">
                                                <rect width="24" height="5.33" fill="#CE1126"/>
                                                <rect y="5.33" width="24" height="5.34" fill="#fff"/>
                                                <rect y="10.67" width="24" height="5.33" fill="#000"/>
                                                <path d="M12 6.3l1.1 1.4-.4 1.6h-1.4l-.4-1.6z" fill="#C09300"/>
                                            </svg>
                                        @endif
                                        <span>{{ $country['label'] }}</span>
                                    </span>
                                    @if (! $country['available'])
                                        <span class="mezan-qnav__soon">{{ __('marketing.header.soon') }}</span>
                                    @endif
                                </button>
                            @endforeach
                        </div>

                        <div class="mezan-qnav__divider" role="separator"></div>

                        <p class="mezan-qnav__mini-title">{{ __('marketing.header.language') }}</p>
                        <div class="mezan-qnav__lang-seg">
                            @foreach ($languages as $code => $label)
                                <a
                                    href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}"
                                    hreflang="{{ str_replace('_', '-', $code) }}"
                                    @class(['mezan-qnav__lang-opt', 'is-active' => $code === $currentLocale])
                                    @if ($code === $currentLocale) aria-current="true" @endif
                                >{{ $label }}</a>
                            @endforeach
                        </div>
                    </div>
                </div>
                <a href="{{ $loginUrl }}" class="mezan-qnav__btn mezan-qnav__btn--primary">{{ __('marketing.log_in') }}</a>
                <a href="{{ $registerUrl }}" data-mezan-cta="header_request_account" class="mezan-qnav__btn mezan-qnav__btn--outline">{{ __('marketing.start_free_now') }}</a>
            </div>

            <button
                type="button"
                data-mezan-nav-toggle
                class="mezan-qnav__burger"
                aria-label="{{ __('marketing.open_menu') }}"
                aria-expanded="false"
            >
                <span data-icon-menu class="grid place-items-center">
                    @include('marketing.partials.icon', ['name' => 'menu', 'class' => 'size-6'])
                </span>
                <span data-icon-close class="place-items-center">
                    @include('marketing.partials.icon', ['name' => 'x', 'class' => 'size-6'])
                </span>
            </button>
        </nav>

        <div data-mezan-nav-panel class="mezan-qnav__panel" hidden>
            <p class="mezan-qnav__panel-title">{{ __('marketing.header.products') }}</p>
            <div class="grid gap-1 sm:grid-cols-2">
                @foreach ($products as $product)
                    <a href="{{ route($product['route'], $localeQuery) }}" class="mezan-qnav__row">
                        <span class="mezan-qnav__row-name">
                            @include('marketing.partials.icon', ['name' => $product['icon'], 'class' => 'size-4'])
                            {{ __('marketing.header.products_menu.'.$product['key'].'.name') }}
                        </span>
                    </a>
                @endforeach
            </div>
            <div class="mt-3 border-t border-border">
                @foreach ($links as $link)
                    <a href="{{ $link['href'] }}" class="block border-b border-border/60 py-3.5 text-base font-medium text-navy">{{ $link['label'] }}</a>
                @endforeach
            </div>
            <div class="mt-5 grid grid-cols-2 gap-2">
                <a href="{{ $loginUrl }}" class="mezan-qnav__btn mezan-qnav__btn--primary text-center">{{ __('marketing.log_in') }}</a>
                <a href="{{ $registerUrl }}" class="mezan-qnav__btn mezan-qnav__btn--outline text-center">{{ __('marketing.start_free_now') }}</a>
            </div>
            <div class="mt-4 flex items-center gap-3 text-sm">
                @include('marketing.partials.flag-sa')
                @foreach ($languages as $code => $label)
                    <a
                        href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}"
                        hreflang="{{ str_replace('_', '-', $code) }}"
                        @class(['font-semibold text-primary' => $code === $currentLocale, 'text-muted-foreground' => $code !== $currentLocale])
                    >{{ $label }}</a>
                @endforeach
            </div>
        </div>
    </div>
</header>
