@extends('marketing.layouts.landing')

@php
    $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
    $about = \App\Support\Marketing\AboutPageContent::copy($locale);
    $team = \App\Support\Marketing\AboutPageContent::team($locale);
    $rtl = \App\Support\Locales::isRtl();
    $ctaArrow = $rtl ? 'arrow-left' : 'arrow-right';
@endphp

@section('content')
<section class="relative overflow-hidden pb-16 pt-8">
    <div class="pattern-geo absolute inset-0 mask-[radial-gradient(70%_60%_at_30%_20%,black,transparent)]" aria-hidden="true"></div>
    <div class="relative mx-auto grid max-w-7xl items-center gap-12 px-5 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)] lg:px-8">
        <div>
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['eyebrow'] }}</p>
            <h1 class="mt-4 max-w-3xl text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $about['h1'] }}</h1>
            <p class="mt-6 max-w-2xl text-lg leading-9 text-muted-foreground">{{ $about['lede'] }}</p>
            <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                <a href="{{ $registerUrl }}" data-mezan-cta="about_hero" class="inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">
                    {{ __('marketing.request_account') }}
                    @include('marketing.partials.icon', ['name' => $ctaArrow, 'class' => 'size-4'])
                </a>
                <a href="#team" class="inline-flex h-12 items-center justify-center rounded-lg border bg-card px-6 text-sm font-semibold text-navy">
                    {{ $about['meet_team'] }}
                </a>
            </div>
        </div>
        <aside class="rounded-3xl border border-border bg-card p-6 shadow-soft sm:p-8">
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['snapshot_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold text-navy">{{ $about['snapshot_title'] }}</h2>
            <p class="mt-3 text-sm leading-7 text-muted-foreground">{{ $about['snapshot_body'] }}</p>
            <dl class="mt-6 grid gap-4 sm:grid-cols-2">
                <div class="rounded-2xl bg-background p-4">
                    <dt class="text-xs font-semibold text-muted-foreground">{{ $about['stat_market_label'] }}</dt>
                    <dd class="mt-1 font-display text-lg font-bold text-navy">{{ $about['stat_market_value'] }}</dd>
                </div>
                <div class="rounded-2xl bg-background p-4">
                    <dt class="text-xs font-semibold text-muted-foreground">{{ $about['stat_base_label'] }}</dt>
                    <dd class="mt-1 font-display text-lg font-bold text-navy">{{ $about['stat_base_value'] }}</dd>
                </div>
                <div class="rounded-2xl bg-background p-4">
                    <dt class="text-xs font-semibold text-muted-foreground">{{ $about['stat_product_label'] }}</dt>
                    <dd class="mt-1 font-display text-lg font-bold text-navy">{{ $about['stat_product_value'] }}</dd>
                </div>
                <div class="rounded-2xl bg-background p-4">
                    <dt class="text-xs font-semibold text-muted-foreground">{{ $about['stat_focus_label'] }}</dt>
                    <dd class="mt-1 font-display text-lg font-bold text-navy">{{ $about['stat_focus_value'] }}</dd>
                </div>
            </dl>
        </aside>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto grid max-w-7xl gap-10 px-5 lg:grid-cols-2 lg:px-8">
        <div>
            <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['story_eyebrow'] }}</p>
            <h2 class="mt-3 text-2xl font-bold text-navy sm:text-3xl">{{ $about['story_title'] }}</h2>
            <p class="mt-5 leading-8 text-muted-foreground">{{ $about['story_p1'] }}</p>
            <p class="mt-4 leading-8 text-muted-foreground">{{ $about['story_p2'] }}</p>
        </div>
        <div class="grid gap-4">
            <article class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">{{ $about['mission_title'] }}</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ $about['mission_body'] }}</p>
            </article>
            <article class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">{{ $about['vision_title'] }}</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">{{ $about['vision_body'] }}</p>
            </article>
        </div>
    </div>
</section>

<section class="py-16">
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
                <article class="rounded-2xl border border-border bg-card p-6 shadow-soft">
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

<section id="team" class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div class="max-w-2xl">
                <p class="text-xs font-semibold tracking-wide text-primary">{{ $about['team_eyebrow'] }}</p>
                <h2 class="mt-3 text-2xl font-bold text-navy sm:text-3xl">{{ $about['team_title'] }}</h2>
                <p class="mt-4 leading-8 text-muted-foreground">{{ $about['team_lede'] }}</p>
            </div>
            <p class="text-sm text-muted-foreground">{{ str_replace(':count', (string) count($team), $about['team_count']) }}</p>
        </div>

        <div class="mt-10 grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($team as $member)
                <article class="mezan-team-card">
                    <div class="mezan-team-photo">
                        <img
                            src="{{ $member['photo_url'] }}"
                            alt="{{ str_replace([':name', ':role'], [$member['name'], $member['role']], $about['team_photo_alt']) }}"
                            width="640"
                            height="640"
                            loading="lazy"
                        >
                    </div>
                    <div class="p-5">
                        <h3 class="text-lg font-bold text-navy">{{ $member['name'] }}</h3>
                        <p class="mt-1 text-sm font-semibold text-primary">{{ $member['role'] }}</p>
                        <p class="mt-3 text-sm leading-7 text-muted-foreground">{{ $member['focus'] }}</p>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="py-16">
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
            <a href="{{ route('home') }}#contact" class="mt-8 inline-flex h-11 items-center justify-center rounded-lg bg-gold px-5 text-sm font-semibold text-navy">
                {{ $about['contact_eyebrow'] }}
            </a>
        </aside>
    </div>
</section>

@include('marketing.partials.landing-cta')
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.about'])
@endsection
