@extends('marketing.layouts.landing')

@php
    $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
    $about = \App\Support\Marketing\AboutPageContent::copy($locale);
    $ceo = \App\Support\Marketing\AboutPageContent::ceo($locale);
    $media = \App\Support\Marketing\AboutPageContent::media();
    $rtl = \App\Support\Locales::isRtl();
    $ctaArrow = $rtl ? 'arrow-left' : 'arrow-right';
@endphp

@section('content')
{{-- Hero --}}
<section class="relative overflow-hidden pb-16 pt-10 lg:pb-24 lg:pt-14">
    <div class="pattern-geo absolute inset-0 mask-[radial-gradient(70%_60%_at_30%_20%,black,transparent)]" aria-hidden="true"></div>
    <div class="relative mx-auto max-w-7xl px-5 lg:px-8">
        <div class="grid items-center gap-12 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]">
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
                    <a href="{{ $registerUrl }}" data-mezan-cta="about_hero" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow transition hover:bg-primary/90">
                        {{ __('marketing.request_account') }}
                        @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-4'])
                    </a>
                    <a href="#ceo" class="inline-flex h-12 items-center justify-center rounded-xl border border-border bg-card px-6 text-sm font-semibold text-navy transition hover:border-primary/40">
                        {{ $about['meet_team'] }}
                    </a>
                </div>
            </div>

            <aside class="overflow-hidden rounded-3xl border border-border bg-card shadow-soft">
                @if ($media['hero_photo_url'] !== '')
                    <div class="aspect-[16/10] w-full overflow-hidden bg-background">
                        <img
                            src="{{ $media['hero_photo_url'] }}"
                            alt="{{ $about['snapshot_title'] }}"
                            class="size-full object-cover"
                            loading="eager"
                        >
                    </div>
                @endif
                <div class="p-6 sm:p-8">
                    <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['snapshot_eyebrow'] }}</p>
                    <h2 class="mt-2.5 text-2xl font-bold text-navy">{{ $about['snapshot_title'] }}</h2>
                    <p class="mt-3 text-sm leading-7 text-muted-foreground">{{ $about['snapshot_body'] }}</p>
                    <dl class="mt-6 grid grid-cols-2 gap-3.5">
                        <div class="rounded-2xl border border-border/60 bg-background p-4">
                            <dt class="text-xs font-medium text-muted-foreground">{{ $about['stat_market_label'] }}</dt>
                            <dd class="mt-1 font-display text-base font-bold text-navy sm:text-lg">{{ $about['stat_market_value'] }}</dd>
                        </div>
                        <div class="rounded-2xl border border-border/60 bg-background p-4">
                            <dt class="text-xs font-medium text-muted-foreground">{{ $about['stat_base_label'] }}</dt>
                            <dd class="mt-1 font-display text-base font-bold text-navy sm:text-lg">{{ $about['stat_base_value'] }}</dd>
                        </div>
                        <div class="rounded-2xl border border-border/60 bg-background p-4">
                            <dt class="text-xs font-medium text-muted-foreground">{{ $about['stat_product_label'] }}</dt>
                            <dd class="mt-1 font-display text-base font-bold text-navy sm:text-lg">{{ $about['stat_product_value'] }}</dd>
                        </div>
                        <div class="rounded-2xl border border-border/60 bg-background p-4">
                            <dt class="text-xs font-medium text-muted-foreground">{{ $about['stat_focus_label'] }}</dt>
                            <dd class="mt-1 font-display text-base font-bold text-navy sm:text-lg">{{ $about['stat_focus_value'] }}</dd>
                        </div>
                    </dl>
                </div>
            </aside>
        </div>
    </div>
</section>

{{-- CEO Portrait & Message --}}
<section id="ceo" class="border-y border-border bg-card py-16 lg:py-24">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="overflow-hidden rounded-[2rem] border border-border bg-background shadow-soft">
            <div class="grid items-stretch lg:grid-cols-[minmax(0,0.78fr)_minmax(0,1.22fr)]">
                <div class="relative flex flex-col justify-between bg-navy p-6 sm:p-8 lg:p-10">
                    <div class="relative overflow-hidden rounded-2xl bg-navy-foreground/5 ring-1 ring-white/10">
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
                    <p class="text-xs font-semibold tracking-widest text-primary uppercase">{{ $ceo['eyebrow'] }}</p>
                    <blockquote class="mt-4 text-2xl font-bold leading-snug text-navy sm:text-3xl lg:text-[2rem] lg:leading-[1.3]">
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
                            <p class="text-sm text-muted-foreground">{{ $ceo['role'] }} — mezan</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

{{-- Story, Mission & Vision --}}
<section class="py-16 lg:py-20">
    <div class="mx-auto grid max-w-7xl gap-10 px-5 lg:grid-cols-2 lg:px-8">
        <div>
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['story_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold text-navy sm:text-3xl">{{ $about['story_title'] }}</h2>
            <p class="mt-5 leading-8 text-muted-foreground">{{ $about['story_p1'] }}</p>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['story_p2'] }}</p>
        </div>
        <div class="grid gap-4">
            <article class="rounded-2xl border border-border bg-card p-7 shadow-soft">
                <span class="inline-block h-1 w-10 rounded-full bg-primary" aria-hidden="true"></span>
                <h3 class="mt-4 text-lg font-bold text-navy">{{ $about['mission_title'] }}</h3>
                <p class="mt-2.5 text-sm leading-7 text-muted-foreground">{{ $about['mission_body'] }}</p>
            </article>
            <article class="rounded-2xl border border-border bg-card p-7 shadow-soft">
                <span class="inline-block h-1 w-10 rounded-full bg-gold" aria-hidden="true"></span>
                <h3 class="mt-4 text-lg font-bold text-navy">{{ $about['vision_title'] }}</h3>
                <p class="mt-2.5 text-sm leading-7 text-muted-foreground">{{ $about['vision_body'] }}</p>
            </article>
        </div>
    </div>
</section>

{{-- Values --}}
<section class="border-y border-border bg-card py-16 lg:py-20">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="max-w-2xl">
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['values_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold text-navy sm:text-3xl">{{ $about['values_title'] }}</h2>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['values_lede'] }}</p>
        </div>
        <div class="mt-10 grid gap-5 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ([
                ['icon' => 'eye', 'title' => $about['value_clarity_title'], 'body' => $about['value_clarity_body']],
                ['icon' => 'shield-check', 'title' => $about['value_trust_title'], 'body' => $about['value_trust_body']],
                ['icon' => 'languages', 'title' => $about['value_local_title'], 'body' => $about['value_local_body']],
                ['icon' => 'workflow', 'title' => $about['value_care_title'], 'body' => $about['value_care_body']],
            ] as $value)
                <article class="rounded-2xl border border-border bg-background p-6 transition hover:border-primary/30">
                    <span class="grid size-11 place-items-center rounded-xl bg-mint text-primary">
                        @include('marketing.partials.icon', ['name' => $value['icon'], 'class' => 'size-5'])
                    </span>
                    <h3 class="mt-5 font-bold text-navy">{{ $value['title'] }}</h3>
                    <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ $value['body'] }}</p>
                </article>
            @endforeach
        </div>
    </div>
</section>

{{-- How we work & Contact --}}
<section class="py-16 lg:py-20">
    <div class="mx-auto grid max-w-7xl gap-6 px-5 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)] lg:px-8">
        <div class="rounded-3xl border border-border bg-card p-8 shadow-soft">
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['work_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold text-navy">{{ $about['work_title'] }}</h2>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['work_body'] }}</p>
            <ul class="mt-6 space-y-3 text-sm leading-7 text-navy">
                <li class="flex gap-3"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-primary"></span>{{ $about['work_point_1'] }}</li>
                <li class="flex gap-3"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-primary"></span>{{ $about['work_point_2'] }}</li>
                <li class="flex gap-3"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-primary"></span>{{ $about['work_point_3'] }}</li>
            </ul>
        </div>
        <aside class="rounded-3xl bg-navy p-8 text-navy-foreground">
            <p class="text-xs font-semibold tracking-wide text-gold">{{ $about['contact_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold">{{ $about['contact_title'] }}</h2>
            <p class="mt-4 text-sm leading-7 text-navy-foreground/70">{{ $about['contact_body'] }}</p>
            <ul class="mt-6 space-y-3 text-sm text-navy-foreground/80">
                <li dir="ltr" class="text-start">{{ $about['contact_email'] }}</li>
                <li dir="ltr" class="text-start">{{ $about['contact_phone'] }}</li>
                <li>{{ $about['contact_address'] }}</li>
                <li>{{ $about['contact_hours'] }}</li>
            </ul>
            <a href="{{ route('home') }}#contact" class="mt-8 inline-flex h-11 items-center justify-center rounded-xl bg-gold px-5 text-sm font-semibold text-navy transition hover:bg-gold/90">
                {{ $about['contact_eyebrow'] }}
            </a>
        </aside>
    </div>
</section>

@include('marketing.partials.landing-cta')
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.about'])
@endsection
