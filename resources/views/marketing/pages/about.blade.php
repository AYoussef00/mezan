@extends('marketing.layouts.landing')

@php
    $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
    $about = \App\Support\Marketing\AboutPageContent::copy($locale);
    $ceo = \App\Support\Marketing\AboutPageContent::ceo($locale);
    $media = \App\Support\Marketing\AboutPageContent::media();
    $rtl = \App\Support\Locales::isRtl();
    $ctaArrow = $rtl ? 'arrow-left' : 'arrow-right';
    $localeQuery = $locale === 'en' ? ['lang' => 'en'] : [];
@endphp

@section('content')
<section class="relative overflow-hidden pb-16 pt-10 lg:pb-24 lg:pt-16">
    <div class="pattern-geo absolute inset-0 mask-[radial-gradient(70%_60%_at_30%_20%,black,transparent)]" aria-hidden="true"></div>
    <div class="relative mx-auto grid max-w-7xl items-center gap-12 px-5 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)] lg:px-8">
        <div>
            <span class="inline-flex items-center gap-2 rounded-full border border-primary/20 bg-mint/60 px-3.5 py-1 text-xs font-semibold tracking-wide text-primary">
                <span class="size-1.5 rounded-full bg-primary"></span>
                {{ $about['eyebrow'] }}
            </span>
            <h1 class="mt-5 max-w-3xl text-3xl font-bold leading-tight tracking-tight text-navy sm:text-4xl lg:text-5xl lg:leading-[1.15]">
                {{ $about['h1'] }}
            </h1>
            <p class="mt-6 max-w-2xl text-lg leading-9 text-muted-foreground">{{ $about['lede'] }}</p>
            <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                <a href="{{ route('home', $localeQuery) }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-navy px-6 text-sm font-semibold text-navy-foreground transition hover:bg-navy/90">
                    {{ $about['hero_primary'] }}
                    @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-4'])
                </a>
                <a href="#leadership" class="inline-flex h-12 items-center justify-center rounded-xl border border-border bg-card px-6 text-sm font-semibold text-navy transition hover:border-primary/40">
                    {{ $about['hero_secondary'] }}
                </a>
            </div>
        </div>

        <aside class="overflow-hidden rounded-3xl bg-navy text-navy-foreground shadow-soft">
            @if ($media['hero_photo_url'] !== '')
                <div class="aspect-[16/10] w-full overflow-hidden">
                    <img src="{{ $media['hero_photo_url'] }}" alt="{{ $about['hero_statement_title'] }}" class="size-full object-cover" loading="eager">
                </div>
            @endif
            <div class="relative p-8 sm:p-10">
                @if ($media['hero_photo_url'] === '')
                    <div class="pattern-geo-light absolute inset-0 opacity-60" aria-hidden="true"></div>
                @endif
                <div class="relative">
                    <p class="font-display text-4xl font-bold tracking-tight text-gold" dir="ltr">mezan</p>
                    <p class="mt-6 text-2xl font-bold leading-snug">{{ $about['hero_statement_title'] }}</p>
                    <p class="mt-4 text-sm leading-7 text-navy-foreground/75">{{ $about['hero_statement_body'] }}</p>
                </div>
            </div>
        </aside>
    </div>
</section>

<section id="who-we-are" class="border-y border-border bg-card py-16 lg:py-24">
    <div class="mx-auto grid max-w-7xl gap-12 px-5 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,0.75fr)] lg:px-8">
        <div>
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['who_eyebrow'] }}</p>
            <h2 class="mt-3 max-w-2xl text-2xl font-bold leading-snug text-navy sm:text-3xl">{{ $about['who_title'] }}</h2>
            <p class="mt-6 leading-8 text-muted-foreground">{{ $about['who_body_1'] }}</p>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['who_body_2'] }}</p>
        </div>
        <dl class="grid grid-cols-2 content-start gap-px overflow-hidden rounded-2xl border border-border bg-border">
            @foreach (['market', 'base', 'product', 'focus'] as $stat)
                <div class="bg-background p-5">
                    <dt class="text-xs font-medium text-muted-foreground">{{ $about['stat_'.$stat.'_label'] }}</dt>
                    <dd class="mt-1.5 font-display text-base font-bold text-navy sm:text-lg">{{ $about['stat_'.$stat.'_value'] }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
</section>

<section id="our-story" class="py-16 lg:py-24">
    <div class="mx-auto max-w-3xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['story_eyebrow'] }}</p>
        <h2 class="mt-3 text-2xl font-bold leading-snug text-navy sm:text-3xl">{{ $about['story_title'] }}</h2>
        <div class="mt-8 space-y-5 border-s-2 border-primary/30 ps-6 text-lg leading-9 text-muted-foreground">
            <p>{{ $about['story_p1'] }}</p>
            <p>{{ $about['story_p2'] }}</p>
            <p>{{ $about['story_p3'] }}</p>
        </div>
    </div>
</section>

<section id="mission-vision" class="pb-16 lg:pb-24">
    <div class="mx-auto grid max-w-7xl gap-6 px-5 md:grid-cols-2 lg:px-8">
        <article class="rounded-3xl bg-navy p-8 text-navy-foreground sm:p-10">
            <p class="text-xs font-semibold tracking-wide text-gold">{{ $about['mission_eyebrow'] }}</p>
            <h2 class="mt-4 text-2xl font-bold leading-snug">{{ $about['mission_title'] }}</h2>
            <p class="mt-4 leading-8 text-navy-foreground/75">{{ $about['mission_body'] }}</p>
        </article>
        <article class="rounded-3xl border border-border bg-card p-8 shadow-soft sm:p-10">
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['vision_eyebrow'] }}</p>
            <h2 class="mt-4 text-2xl font-bold leading-snug text-navy">{{ $about['vision_title'] }}</h2>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['vision_body'] }}</p>
        </article>
    </div>
</section>

<section id="philosophy" class="border-y border-border bg-card py-16 lg:py-24">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="max-w-2xl">
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['philosophy_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold leading-snug text-navy sm:text-3xl">{{ $about['philosophy_title'] }}</h2>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['philosophy_lede'] }}</p>
        </div>
        <ol class="mt-12 grid gap-8 md:grid-cols-3">
            @foreach ([1, 2, 3] as $n)
                <li class="border-t-2 border-navy pt-6">
                    <span class="font-display text-sm font-bold text-primary" dir="ltr">0{{ $n }}</span>
                    <h3 class="mt-3 text-lg font-bold text-navy">{{ $about['philosophy_'.$n.'_title'] }}</h3>
                    <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ $about['philosophy_'.$n.'_body'] }}</p>
                </li>
            @endforeach
        </ol>
    </div>
</section>

<section id="values" class="py-16 lg:py-24">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="max-w-2xl">
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['values_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold leading-snug text-navy sm:text-3xl">{{ $about['values_title'] }}</h2>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['values_lede'] }}</p>
        </div>
        <div class="mt-10 grid gap-5 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ([1 => 'calculator', 2 => 'eye', 3 => 'languages', 4 => 'workflow'] as $n => $icon)
                <article class="rounded-2xl border border-border bg-card p-6 transition hover:border-primary/30">
                    <span class="grid size-11 place-items-center rounded-xl bg-mint text-primary">
                        @include('marketing.partials.icon', ['name' => $icon, 'class' => 'size-5'])
                    </span>
                    <h3 class="mt-5 font-bold text-navy">{{ $about['value_'.$n.'_title'] }}</h3>
                    <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ $about['value_'.$n.'_body'] }}</p>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section id="leadership" class="border-y border-border bg-card py-16 lg:py-24">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="overflow-hidden rounded-[2rem] border border-border bg-background shadow-soft">
            <div class="grid items-stretch lg:grid-cols-[minmax(0,0.78fr)_minmax(0,1.22fr)]">
                <div class="flex flex-col justify-between bg-navy p-6 sm:p-8 lg:p-10">
                    <div class="overflow-hidden rounded-2xl ring-1 ring-white/10">
                        <div class="aspect-[4/5] w-full overflow-hidden">
                            <img
                                src="{{ $ceo['photo_url'] }}"
                                alt="{{ str_replace([':name', ':role'], [$ceo['name'], $ceo['role']], $about['ceo_photo_alt']) }}"
                                class="size-full object-cover object-top"
                                width="720"
                                height="900"
                                loading="lazy"
                            >
                        </div>
                    </div>
                    <div class="mt-6 border-t border-white/10 pt-5 text-navy-foreground">
                        <p class="text-lg font-bold tracking-tight">{{ $ceo['name'] }}</p>
                        <p class="mt-1 text-sm font-medium text-gold">{{ $ceo['role'] }}</p>
                    </div>
                </div>

                <div class="flex flex-col justify-center p-7 sm:p-10 lg:p-14">
                    <p class="text-xs font-semibold tracking-wide text-primary">{{ $ceo['eyebrow'] }}</p>
                    <blockquote class="mt-4 text-2xl font-bold leading-snug text-navy sm:text-3xl lg:leading-[1.3]">
                        “{{ $ceo['headline'] }}”
                    </blockquote>
                    <div class="mt-7 space-y-4 text-base leading-8 text-muted-foreground">
                        @foreach ($ceo['paragraphs'] as $paragraph)
                            <p>{{ $paragraph }}</p>
                        @endforeach
                    </div>
                    <div class="mt-9 flex items-center gap-4 border-t border-border pt-6">
                        <span class="h-10 w-1 rounded-full bg-primary" aria-hidden="true"></span>
                        <div>
                            <p class="font-bold text-navy">{{ $ceo['name'] }}</p>
                            <p class="text-sm text-muted-foreground">{{ $ceo['role'] }}{{ $locale === 'ar' ? '، ' : ', ' }}mezan</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<section id="commitment" class="py-16 lg:py-24">
    <div class="mx-auto grid max-w-7xl gap-12 px-5 lg:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)] lg:px-8">
        <div>
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['commitment_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold leading-snug text-navy sm:text-3xl">{{ $about['commitment_title'] }}</h2>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['commitment_lede'] }}</p>
        </div>
        <ul class="grid gap-5 sm:grid-cols-2">
            @foreach ([1 => 'shield-check', 2 => 'trending-up', 3 => 'percent', 4 => 'check-circle'] as $n => $icon)
                <li class="rounded-2xl border border-border bg-card p-6">
                    <span class="grid size-10 place-items-center rounded-lg bg-navy text-gold">
                        @include('marketing.partials.icon', ['name' => $icon, 'class' => 'size-5'])
                    </span>
                    <h3 class="mt-4 font-bold text-navy">{{ $about['commitment_'.$n.'_title'] }}</h3>
                    <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ $about['commitment_'.$n.'_body'] }}</p>
                </li>
            @endforeach
        </ul>
    </div>
</section>

<section id="get-to-know-us" class="px-5 pb-16 lg:px-8 lg:pb-24">
    <div class="relative mx-auto max-w-6xl overflow-hidden rounded-3xl bg-navy px-6 py-14 text-navy-foreground sm:px-12">
        <div class="pattern-geo-light absolute inset-0 opacity-60" aria-hidden="true"></div>
        <div class="relative grid gap-10 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)] lg:items-center">
            <div>
                <h2 class="text-2xl font-bold sm:text-3xl">{{ $about['closing_title'] }}</h2>
                <p class="mt-4 max-w-xl leading-8 text-navy-foreground/75">{{ $about['closing_body'] }}</p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                    <a href="{{ $registerUrl }}" data-mezan-cta="about_closing" class="inline-flex h-12 items-center justify-center rounded-xl bg-gold px-6 text-sm font-semibold text-navy transition hover:bg-gold/90">
                        {{ $about['closing_primary'] }}
                    </a>
                    <a href="{{ route('home', $localeQuery) }}#contact" class="inline-flex h-12 items-center justify-center rounded-xl border border-white/20 px-6 text-sm font-semibold text-navy-foreground transition hover:bg-white/5">
                        {{ $about['closing_secondary'] }}
                    </a>
                </div>
            </div>
            <div class="rounded-2xl border border-white/10 bg-white/5 p-6">
                <p class="text-xs font-semibold tracking-wide text-gold">{{ $about['contact_eyebrow'] }}</p>
                <ul class="mt-4 space-y-3 text-sm text-navy-foreground/85">
                    <li class="flex items-center gap-3">
                        @include('marketing.partials.icon', ['name' => 'mail', 'class' => 'size-4 shrink-0 text-gold'])
                        <a href="mailto:{{ $about['contact_email'] }}" dir="ltr" class="hover:text-gold">{{ $about['contact_email'] }}</a>
                    </li>
                    <li class="flex items-center gap-3">
                        @include('marketing.partials.icon', ['name' => 'phone', 'class' => 'size-4 shrink-0 text-gold'])
                        <a href="tel:{{ preg_replace('/\s+/', '', $about['contact_phone']) }}" dir="ltr" class="hover:text-gold">{{ $about['contact_phone'] }}</a>
                    </li>
                    <li class="flex items-center gap-3">
                        @include('marketing.partials.icon', ['name' => 'map-pin', 'class' => 'size-4 shrink-0 text-gold'])
                        <span>{{ $about['contact_address'] }}</span>
                    </li>
                    <li class="flex items-center gap-3">
                        @include('marketing.partials.icon', ['name' => 'clock', 'class' => 'size-4 shrink-0 text-gold'])
                        <span>{{ $about['contact_hours'] }}</span>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</section>

@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.about'])
@endsection
