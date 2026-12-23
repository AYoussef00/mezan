@php
    $localeQuery = $localeQuery ?? [\App\Support\Locales::QUERY => app()->getLocale()];
    $loginUrl = $loginUrl ?? route('login', $localeQuery);
    $registerUrl = $registerUrl ?? (\App\Support\SiteSettings::registrationsEnabled()
        ? route('register', $localeQuery)
        : route('home', $localeQuery).'#register');
    $homeUrl = route('home', $localeQuery);
    $onHome = request()->routeIs('home');
    $sectionHref = fn (string $hash) => $onHome ? $hash : $homeUrl.$hash;
    $contactEmail = (string) config('seo.contact_email', 'hello@mezan.sa');
    $contactPhone = (string) config('seo.contact_phone', '920000000');
    $phoneHref = 'tel:'.preg_replace('/\s+/', '', $contactPhone);
    $footerLinks = [
        ['href' => $sectionHref('#fatin'), 'label' => __('marketing.nav.fatin')],
        ['href' => $sectionHref('#products'), 'label' => __('marketing.nav.products')],
        ['href' => $sectionHref('#sectors'), 'label' => __('marketing.nav.sectors')],
        ['href' => $sectionHref('#proof'), 'label' => __('marketing.nav.proof')],
        ['href' => $sectionHref('#faq'), 'label' => __('marketing.nav.faq')],
        ['href' => route('marketing.about', $localeQuery), 'label' => __('marketing.nav.about')],
        ['href' => $sectionHref('#contact'), 'label' => __('marketing.contact.eyebrow')],
    ];
    $productLinks = [
        ['href' => route('marketing.accounting-software', $localeQuery), 'label' => __('marketing.footer.accounting')],
        ['href' => route('marketing.invoicing', $localeQuery), 'label' => __('marketing.footer.invoicing')],
        ['href' => route('marketing.sales-and-purchases', $localeQuery), 'label' => __('marketing.footer.sales_purchases')],
        ['href' => route('marketing.financial-reports', $localeQuery), 'label' => __('marketing.footer.reports')],
        ['href' => route('marketing.vat-management', $localeQuery), 'label' => __('marketing.footer.vat')],
        ['href' => route('marketing.multi-company-accounting', $localeQuery), 'label' => __('marketing.footer.multi')],
    ];
@endphp

<footer id="contact" class="mezan-site-footer">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        @if ($showFooterCta ?? true)
        <div class="mezan-footer-cta">
            <div>
                <p class="text-xs font-semibold tracking-wide text-primary">{{ __('marketing.footer.cta_eyebrow') }}</p>
                <h2 class="mt-2 text-2xl font-bold text-navy sm:text-3xl">{{ __('marketing.footer.cta_title') }}</h2>
                <p class="mt-2 max-w-xl text-sm leading-7 text-muted-foreground">{{ __('marketing.footer.cta_body') }}</p>
            </div>
            <div class="flex flex-col gap-3 sm:flex-row">
                <a href="{{ $registerUrl }}" class="inline-flex h-11 items-center justify-center rounded-lg bg-primary px-5 text-sm font-semibold text-primary-foreground">
                    {{ __('marketing.request_account') }}
                </a>
                <a href="{{ $loginUrl }}" class="inline-flex h-11 items-center justify-center rounded-lg border border-border bg-card px-5 text-sm font-semibold text-navy">
                    {{ __('marketing.log_in') }}
                </a>
            </div>
        </div>
        @endif

        <div class="grid grid-cols-2 gap-x-6 gap-y-10 py-12 lg:grid-cols-[minmax(0,1.4fr)_1fr_1fr_1.1fr]">
            <div class="col-span-2 lg:col-span-1">
                <a href="{{ $homeUrl }}" aria-label="{{ __('marketing.brand_home') }}">
                    @include('marketing.partials.logo')
                </a>
                <p class="mt-4 max-w-sm text-sm leading-7 text-muted-foreground">{{ __('marketing.footer.about') }}</p>
                <p class="mt-4 text-sm font-semibold text-navy">{{ __('marketing.footer.tagline') }}</p>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-navy">{{ __('marketing.footer.product') }}</h2>
                <ul class="mt-4 space-y-2.5 text-sm text-muted-foreground">
                    @foreach ($productLinks as $link)
                        <li><a href="{{ $link['href'] }}" class="mezan-footer-link">{{ $link['label'] }}</a></li>
                    @endforeach
                </ul>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-navy">{{ __('marketing.footer.company') }}</h2>
                <ul class="mt-4 space-y-2.5 text-sm text-muted-foreground">
                    @foreach ($footerLinks as $link)
                        <li><a href="{{ $link['href'] }}" class="mezan-footer-link">{{ $link['label'] }}</a></li>
                    @endforeach
                </ul>
            </div>

            <div class="col-span-2 lg:col-span-1">
                <h2 class="text-sm font-semibold text-navy">{{ __('marketing.footer.contact') }}</h2>
                <ul class="mt-4 space-y-3 text-sm text-muted-foreground">
                    <li>
                        @php
                            [$emailUser, $emailDomain] = array_pad(explode('@', $contactEmail, 2), 2, '');
                        @endphp
                        <a
                            href="#contact"
                            class="mezan-footer-link"
                            dir="ltr"
                            data-mezan-email
                            data-u="{{ $emailUser }}"
                            data-d="{{ $emailDomain }}"
                        ><span>{{ $emailUser }}</span>&#64;<span>{{ $emailDomain }}</span></a>
                    </li>
                    <li>
                        <a href="{{ $phoneHref }}" class="mezan-footer-link" dir="ltr">{{ $contactPhone }}</a>
                    </li>
                    <li>{{ __('marketing.contact.address') }}</li>
                    <li>{{ __('marketing.contact.hours') }}</li>
                </ul>
            </div>
        </div>

        <div class="flex flex-col gap-3 border-t border-border py-5 text-xs text-muted-foreground sm:flex-row sm:items-center sm:justify-between">
            <p>© {{ date('Y') }} mezan. {{ __('marketing.footer.rights') }}</p>
            <div class="flex items-center gap-4">
                <a href="{{ request()->fullUrlWithQuery(['lang' => 'ar']) }}" class="mezan-footer-link" hreflang="ar" @if (app()->getLocale() === 'ar') aria-current="true" @endif>العربية</a>
                <a href="{{ request()->fullUrlWithQuery(['lang' => 'en']) }}" class="mezan-footer-link" hreflang="en" @if (app()->getLocale() === 'en') aria-current="true" @endif>English</a>
            </div>
        </div>
    </div>
</footer>
