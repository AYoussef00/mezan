@php
    $related = $related ?? [
        ['route' => 'marketing.about', 'label' => __('marketing.nav.about')],
        ['route' => 'marketing.accounting-software', 'label' => __('marketing.footer.accounting')],
        ['route' => 'marketing.invoicing', 'label' => __('marketing.footer.invoicing')],
        ['route' => 'marketing.financial-reports', 'label' => __('marketing.footer.reports')],
        ['route' => 'marketing.sales-and-purchases', 'label' => __('marketing.footer.sales_purchases')],
        ['route' => 'marketing.vat-management', 'label' => __('marketing.footer.vat')],
        ['route' => 'marketing.multi-company-accounting', 'label' => __('marketing.footer.multi')],
    ];
    $currentRoute = $currentRoute ?? null;
@endphp
<section class="border-t border-border bg-card py-14">
    <div class="mx-auto max-w-5xl px-5 lg:px-8">
        <h2 class="text-xl font-bold text-navy">{{ __('marketing.related_title') }}</h2>
        <ul class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($related as $item)
                @if ($currentRoute !== $item['route'])
                    <li>
                        <a href="{{ route($item['route']) }}" class="block rounded-xl border border-border bg-background px-4 py-3 text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">
                            {{ $item['label'] }}
                        </a>
                    </li>
                @endif
            @endforeach
            <li>
                <a href="{{ route('home') }}" class="block rounded-xl border border-border bg-background px-4 py-3 text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">
                    {{ __('marketing.related_home') }}
                </a>
            </li>
        </ul>
    </div>
</section>
