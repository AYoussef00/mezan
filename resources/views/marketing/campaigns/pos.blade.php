@extends('marketing.campaigns.layout')

@php
    $p = 'campaigns.pos';
    $demo = trans("{$p}.demo");
    $isAr = app()->getLocale() === 'ar';
    $arrow = $isAr ? 'arrow-left' : 'arrow-right';
    $riyadhNow = now('Asia/Riyadh');
    $nextYear = $riyadhNow->month === 12 ? $riyadhNow->year + 1 : $riyadhNow->year;
    $hasSocial = $rating || $stats !== [] || $testimonials !== [];
    $reviewsLine = $rating
        ? ($rating['count']
            ? __('campaigns.rating.reviews', ['count' => '+'.number_format($rating['count']), 'source' => $rating['source'] ?: 'Google'])
            : __('campaigns.rating.reviews_no_count', ['source' => $rating['source'] ?: 'Google']))
        : null;
@endphp

@section('content')
    {{-- Hero + lead form --}}
    <section class="mx-auto max-w-6xl px-4 pt-6 sm:px-5 lg:px-8 lg:pt-10">
        <div class="mezan-campaign-hero">
            <div class="mezan-campaign-hero__copy">
                <span class="mezan-campaign-pill">
                    <span class="mezan-campaign-pill__dot" aria-hidden="true"></span>
                    {{ __("{$p}.pill") }}
                </span>

                <h1 class="mezan-campaign-title">
                    {{ __("{$p}.title_before") }}
                    <span class="mezan-campaign-mark">{{ __("{$p}.title_highlight") }}</span>{{ __("{$p}.title_after") }}
                </h1>

                <p class="mt-5 max-w-xl text-lg leading-9 text-muted-foreground">{{ __("{$p}.lede") }}</p>
                <p class="mt-6 text-sm font-semibold text-navy">{{ __("{$p}.note") }}</p>

                <ul class="mt-6 space-y-3 text-sm">
                    <li class="flex items-center gap-3 font-semibold text-navy">
                        <span class="mezan-campaign-trust-icon">@include('marketing.partials.icon', ['name' => 'qr-code', 'class' => 'size-4'])</span>
                        {{ __("{$p}.trust.qr") }}
                    </li>
                    <li class="flex items-center gap-3 text-navy">
                        <span class="mezan-campaign-trust-icon">@include('marketing.partials.icon', ['name' => 'wifi-off', 'class' => 'size-4'])</span>
                        {{ __("{$p}.trust.device") }}
                    </li>
                    @if ($rating)
                        <li class="flex flex-wrap items-center gap-x-2 gap-y-1 text-muted-foreground">
                            @include('marketing.campaigns.partials.stars', ['score' => $rating['score']])
                            <span class="font-bold text-navy" dir="ltr">{{ __('campaigns.rating.score', ['score' => $rating['score']]) }}</span>
                            <span aria-hidden="true">·</span>
                            <span>{{ $reviewsLine }}</span>
                        </li>
                    @endif
                    <li class="flex items-center gap-3 text-muted-foreground">
                        <span class="mezan-campaign-trust-icon">@include('marketing.partials.icon', ['name' => 'clock', 'class' => 'size-4'])</span>
                        {{ __("{$p}.trust.support", ['hours' => __('marketing.contact.hours')]) }}
                    </li>
                </ul>
            </div>

            @include('marketing.campaigns.partials.lead-form', [
                'activityLabel' => __("{$p}.activity_label"),
                'sizeLabel' => __("{$p}.size_label"),
            ])
        </div>
    </section>

    {{-- Product demo --}}
    <section class="mx-auto max-w-5xl px-5 pt-20 lg:px-8" aria-labelledby="demo-title">
        <h2 id="demo-title" class="mezan-campaign-h2">{{ $demo['title'] }}</h2>
        <span class="mezan-campaign-h2-rule" aria-hidden="true"></span>

        <div class="mezan-campaign-demo" data-campaign-demo>
            <div class="mezan-campaign-demo__window">
                <div class="mezan-campaign-demo__tabs" role="tablist" aria-label="{{ $demo['title'] }}">
                    @foreach ($demo['tabs'] as $key => $label)
                        <button type="button" role="tab" id="demo-tab-{{ $key }}" aria-controls="demo-panel-{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" data-demo-tab>
                            <span aria-hidden="true"></span>{{ $label }}
                        </button>
                    @endforeach
                </div>

                {{-- Sell --}}
                <div class="mezan-campaign-demo__panel" role="tabpanel" id="demo-panel-sell" aria-labelledby="demo-tab-sell" data-demo-panel>
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-sm font-bold text-navy">{{ $demo['register'] }}</p>
                        <span class="mezan-campaign-offline">
                            @include('marketing.partials.icon', ['name' => 'wifi-off', 'class' => 'size-3.5'])
                            {{ $demo['offline'] }}
                        </span>
                    </div>
                    <div class="mt-4 grid gap-4 sm:grid-cols-[1.2fr_1fr]">
                        <div class="grid grid-cols-3 gap-2">
                            @foreach ($demo['products'] as $product)
                                <div class="mezan-campaign-product {{ $loop->index === 0 || $loop->index === 2 ? 'is-picked' : '' }}">
                                    <span class="block truncate text-xs font-semibold text-navy">{{ $product['name'] }}</span>
                                    <span class="mt-1 block text-[11px] text-muted-foreground" dir="ltr">{{ $product['price'] }}</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="rounded-xl border border-border bg-white p-3 text-xs">
                            @foreach ($demo['cart'] as $line)
                                <div class="flex items-center justify-between border-b border-border/70 py-1.5">
                                    <span class="text-navy">{{ $line['name'] }} <span class="text-muted-foreground" dir="ltr">×{{ $line['qty'] }}</span></span>
                                    <span class="font-semibold text-navy" dir="ltr">{{ $line['total'] }}</span>
                                </div>
                            @endforeach
                            <div class="flex items-center justify-between pt-2 text-muted-foreground">
                                <span>{{ $demo['vat'] }}</span><span dir="ltr">4.17</span>
                            </div>
                            <div class="mt-1 flex items-center justify-between text-sm font-bold text-navy">
                                <span>{{ $demo['total'] }}</span><span dir="ltr">32.00 {{ $demo['currency'] }}</span>
                            </div>
                            <div class="mt-2 grid grid-cols-2 gap-1.5 text-[11px]">
                                <span class="rounded-md bg-mint px-2 py-1 text-navy">{{ $demo['cash'] }} <b dir="ltr">20.00</b></span>
                                <span class="rounded-md bg-mint px-2 py-1 text-navy">{{ $demo['mada'] }} <b dir="ltr">12.00</b></span>
                            </div>
                            <span class="mt-2 block rounded-lg bg-primary py-2 text-center text-xs font-bold text-white">{{ $demo['pay'] }}</span>
                        </div>
                    </div>
                </div>

                {{-- Receipt --}}
                <div class="mezan-campaign-demo__panel" role="tabpanel" id="demo-panel-receipt" aria-labelledby="demo-tab-receipt" data-demo-panel hidden>
                    <div class="flex flex-col items-center gap-3 sm:flex-row sm:items-start sm:justify-center sm:gap-8">
                        <div class="mezan-campaign-receipt">
                            <p class="text-center text-sm font-bold">{{ $demo['receipt']['store'] }}</p>
                            <p class="text-center text-[10px]">{{ $demo['receipt']['vat_no'] }}</p>
                            <p class="mt-1 text-center text-[10px] font-semibold">{{ $demo['receipt']['kind'] }}</p>
                            <div class="mezan-campaign-receipt__rule"></div>
                            <div class="flex justify-between text-[10px]"><span dir="ltr">{{ $demo['receipt']['number'] }}</span><span dir="ltr">{{ $demo['receipt']['date'] }}</span></div>
                            <div class="mezan-campaign-receipt__rule"></div>
                            @foreach ($demo['cart'] as $line)
                                <div class="flex justify-between text-[11px]"><span>{{ $line['name'] }} ×{{ $line['qty'] }}</span><span dir="ltr">{{ $line['total'] }}</span></div>
                            @endforeach
                            <div class="mezan-campaign-receipt__rule"></div>
                            <div class="flex justify-between text-[10px]"><span>{{ $demo['vat'] }}</span><span dir="ltr">4.17</span></div>
                            <div class="flex justify-between text-xs font-bold"><span>{{ $demo['total'] }}</span><span dir="ltr">32.00</span></div>
                            <div class="mx-auto mt-3 w-24">
                                @if ($demoQr)
                                    <div class="mezan-campaign-qr" role="img" aria-label="ZATCA QR">{!! $demoQr !!}</div>
                                @else
                                    @include('marketing.partials.icon', ['name' => 'qr-code', 'class' => 'size-24 text-navy'])
                                @endif
                            </div>
                            <p class="mt-2 text-center text-[10px]">{{ $demo['receipt']['thanks'] }}</p>
                        </div>
                        <span class="mezan-campaign-offline mezan-campaign-offline--ok">
                            @include('marketing.partials.icon', ['name' => 'printer', 'class' => 'size-3.5'])
                            {{ $demo['receipt']['paper'] }}
                        </span>
                    </div>
                </div>

                {{-- Close shift --}}
                <div class="mezan-campaign-demo__panel" role="tabpanel" id="demo-panel-shift" aria-labelledby="demo-tab-shift" data-demo-panel hidden>
                    <p class="text-sm font-bold text-navy">{{ $demo['shift']['title'] }}</p>
                    <dl class="mt-3 divide-y divide-border/70 rounded-xl border border-border bg-white px-3 text-xs">
                        @foreach ([['opening', '500.00'], ['cash_sales', '2,340.00'], ['refunds', '-46.00'], ['expected', '2,794.00'], ['counted', '2,790.00']] as [$key, $value])
                            <div class="flex items-center justify-between py-2 {{ $key === 'expected' ? 'font-bold text-navy' : 'text-muted-foreground' }}">
                                <dt>{{ $demo['shift'][$key] }}</dt><dd dir="ltr">{{ $value }}</dd>
                            </div>
                        @endforeach
                        <div class="flex items-center justify-between py-2 font-bold text-destructive">
                            <dt>{{ $demo['shift']['difference'] }}</dt><dd dir="ltr">-4.00</dd>
                        </div>
                    </dl>
                    <p class="mt-2 text-[11px] text-primary">{{ $demo['shift']['posted'] }}</p>
                    <p class="mt-4 text-xs font-semibold text-navy">{{ $demo['shift']['by_method'] }}</p>
                    <div class="mt-2 flex h-16 items-end gap-2" aria-hidden="true">
                        @foreach ([['cash', 70], ['card', 100], ['transfer', 22]] as [$method, $height])
                            <div class="flex flex-1 flex-col items-center gap-1">
                                <span class="w-full rounded-t-md {{ $method === 'card' ? 'bg-primary' : 'bg-mint' }}" style="height: {{ $height }}%"></span>
                                <span class="text-[10px] text-muted-foreground">{{ $method === 'cash' ? $demo['cash'] : $demo['shift'][$method] }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="mezan-campaign-demo__toast" aria-hidden="true" data-demo-toast>
                <span class="mezan-campaign-trust-icon">@include('marketing.partials.icon', ['name' => 'check-circle', 'class' => 'size-4'])</span>
                <span>
                    <b class="block text-xs text-navy" data-toast-title data-queued="{{ $demo['queued'] }}" data-synced="{{ $demo['synced'] }}">{{ $demo['queued'] }}</b>
                    <small class="block text-[10px] text-muted-foreground" data-toast-detail data-synced="{{ $demo['synced_detail'] }}">{{ $demo['offline'] }}</small>
                </span>
            </div>
            <p class="mt-3 text-center text-[11px] text-muted-foreground">{{ __('campaigns.layout.demo_label') }}</p>
        </div>

        <ul class="mt-10 grid gap-x-10 lg:grid-cols-2">
            @foreach (trans("{$p}.features") as $feature)
                <li class="mezan-campaign-feature">
                    <span class="mezan-campaign-trust-icon">@include('marketing.partials.icon', ['name' => $feature['icon'], 'class' => 'size-4'])</span>
                    {{ $feature['title'] }}
                </li>
            @endforeach
        </ul>
        <p class="mx-auto mt-6 max-w-3xl text-center text-xs leading-6 text-muted-foreground">{{ __("{$p}.features_note") }}</p>
        <div class="mt-6 text-center">
            <a href="#lead" data-mezan-cta="demo_register" class="mezan-campaign-button">
                {{ __('campaigns.layout.cta_sticky') }}
                @include('marketing.partials.icon', ['name' => $arrow, 'class' => 'size-4'])
            </a>
        </div>
    </section>

    {{-- FAQ --}}
    <section class="mx-auto max-w-3xl px-5 pt-24 lg:px-8" aria-labelledby="faq-title">
        <h2 id="faq-title" class="mezan-campaign-h2">{{ __("{$p}.faq_title") }}</h2>
        <span class="mezan-campaign-h2-rule" aria-hidden="true"></span>
        <div class="mt-8 space-y-3">
            @foreach (trans("{$p}.faq") as $item)
                <details class="mezan-campaign-faq" @if ($loop->first) open @endif>
                    <summary>
                        <span>{{ $item['q'] }}</span>
                        @include('marketing.partials.icon', ['name' => 'plus', 'class' => 'mezan-campaign-faq__icon size-4'])
                    </summary>
                    <p>{{ $item['a'] }}</p>
                </details>
            @endforeach
        </div>
    </section>

    {{-- Social proof: rendered only from real, admin-entered data --}}
    @if ($hasSocial)
        <section class="mezan-campaign-social mt-24" aria-labelledby="social-title">
            <div class="mx-auto max-w-5xl px-5 lg:px-8">
                <h2 id="social-title" class="mezan-campaign-h2">
                    {{ __("{$p}.social_brand") }} <span class="text-primary">{{ __("{$p}.social_title") }}</span>
                </h2>
                <p class="mt-3 text-center text-sm text-muted-foreground">{{ __("{$p}.social_lede") }}</p>

                @if ($stats !== [])
                    <div class="mt-10 grid divide-y divide-border sm:grid-flow-col sm:divide-x sm:divide-y-0 rtl:sm:divide-x-reverse">
                        @foreach ($stats as $stat)
                            <div class="px-6 py-4 text-center">
                                <p class="font-display text-3xl font-bold text-primary sm:text-4xl">{{ $stat['value'] }}</p>
                                <span class="mezan-campaign-h2-rule mt-3" aria-hidden="true"></span>
                                <p class="mt-2 text-sm text-muted-foreground">{{ $stat['label'] }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($rating)
                    <p class="mt-8 flex flex-wrap items-center justify-center gap-2 text-sm text-navy">
                        @include('marketing.campaigns.partials.stars', ['score' => $rating['score']])
                        <b dir="ltr">{{ __('campaigns.rating.score', ['score' => $rating['score']]) }}</b>
                        <span aria-hidden="true">·</span>
                        <span>{{ $reviewsLine }}</span>
                    </p>
                @endif

                @if ($testimonials !== [])
                    <div class="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($testimonials as $testimonial)
                            <figure class="mezan-campaign-quote">
                                <blockquote class="text-sm leading-7 text-navy">“{{ $testimonial['quote'] }}”</blockquote>
                                <figcaption class="mt-4 flex items-center gap-3">
                                    <span class="grid size-9 place-items-center rounded-full bg-mint font-bold text-primary">{{ mb_substr($testimonial['name'], 0, 1) }}</span>
                                    <span>
                                        <b class="block text-sm text-navy">{{ $testimonial['name'] }}</b>
                                        @if ($testimonial['role'] !== '')
                                            <small class="block text-xs text-muted-foreground">{{ $testimonial['role'] }}</small>
                                        @endif
                                    </span>
                                </figcaption>
                            </figure>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    @endif

    {{-- Closing call to action --}}
    <section class="mx-auto max-w-6xl px-4 pt-24 sm:px-5 lg:px-8" aria-labelledby="final-title">
        <div class="mezan-campaign-final">
            <span class="mezan-campaign-pill mezan-campaign-pill--dark">{{ $offer['badge'] ?? '' ?: __("{$p}.final_eyebrow") }}</span>
            <h2 id="final-title" class="mt-4 font-display text-3xl font-bold text-white sm:text-4xl">{{ __("{$p}.final_title", ['year' => $nextYear]) }}</h2>
            <p class="mx-auto mt-3 max-w-xl text-base leading-8 text-white/75">{{ $offer['headline'] ?? __("{$p}.final_lede") }}</p>
            @if ($offer && ($offer['note'] !== '' || $offer['ends_at']))
                <p class="mt-2 text-sm text-gold">{{ $offer['note'] !== '' ? $offer['note'] : __('campaigns.offer.ends', ['date' => $offer['ends_at']->locale(app()->getLocale())->isoFormat('D MMMM YYYY')]) }}</p>
            @endif
            <a href="#lead" data-mezan-cta="final_register" class="mezan-campaign-button mezan-campaign-button--gold mt-7">
                {{ __("{$p}.final_cta") }}
                @include('marketing.partials.icon', ['name' => $arrow, 'class' => 'size-4'])
            </a>
            @if ($rating)
                <p class="mt-5 text-xs text-white/60">{{ __('campaigns.rating.stars', ['score' => $rating['score']]) }} · {{ $reviewsLine }}</p>
            @endif
        </div>
    </section>
@endsection
