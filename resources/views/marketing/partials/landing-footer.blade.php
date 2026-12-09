<footer class="mt-20 bg-navy text-navy-foreground">
    <div class="mx-auto grid max-w-7xl gap-12 px-5 py-16 lg:grid-cols-[minmax(0,2fr)_1fr_1fr] lg:px-8">
        <div>
            @include('marketing.partials.logo', ['light' => true])
            <p class="mt-5 max-w-sm leading-7 text-navy-foreground/65">{{ __('marketing.footer.about') }}</p>
            <p class="mt-6 font-display text-gold">{{ __('marketing.footer.tagline') }}</p>
        </div>
        <div>
            <h2 class="text-sm font-semibold text-gold">{{ __('marketing.footer.product') }}</h2>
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
            <h2 class="text-sm font-semibold text-gold">{{ __('marketing.footer.contact') }}</h2>
            <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                <li dir="ltr" class="text-start">{{ config('seo.contact_email') }}</li>
                <li dir="ltr" class="text-start">{{ config('seo.contact_phone') }}</li>
                <li>{{ __('marketing.contact.city') }}</li>
            </ul>
        </div>
    </div>
    <div class="border-t border-navy-foreground/10">
        <div class="mx-auto flex max-w-7xl flex-col gap-3 px-5 py-6 text-xs text-navy-foreground/55 sm:flex-row sm:items-center sm:justify-between lg:px-8">
            <p>© {{ date('Y') }} {{ config('app.name', 'MEZAN') }}. {{ __('marketing.footer.rights') }}</p>
            <div class="flex gap-5">
                <a href="{{ route('home') }}#contact" class="transition hover:text-navy-foreground">{{ __('marketing.contact.eyebrow') }}</a>
                <a href="{{ route('home') }}" class="transition hover:text-navy-foreground">{{ __('marketing.nav.home') }}</a>
            </div>
        </div>
    </div>
</footer>
