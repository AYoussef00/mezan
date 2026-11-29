@php
    $sar = fn (int $n) => number_format($n, 0, '.', ',').' ر.س';
    // Public self-serve signup is closed — leads go to the hero interest form.
    $registerUrl = '#register';

    $navLinks = [
        ['href' => '#home', 'label' => 'الرئيسية'],
        ['href' => '#features', 'label' => 'المميزات'],
        ['href' => '#solutions', 'label' => 'الحلول'],
        ['href' => '#how', 'label' => 'كيف يعمل'],
        ['href' => '#faq', 'label' => 'الأسئلة الشائعة'],
    ];

    $faqItems = [
        ['q' => 'هل ميزان مناسب للمنشآت الصغيرة والمتوسطة؟', 'a' => 'نعم، ميزان مناسب للمنشآت اللي تحتاج تنظّم حساباتها وتتابع عملياتها المالية، سواء كانت مؤسسة صغيرة أو شركة لديها عدة فروع. ويمكنك التواصل معنا للتأكد من ملاءمة النظام لطبيعة نشاطك.'],
        ['q' => 'هل أحتاج أثبّت برنامج على جهازي؟', 'a' => 'لا، ميزان منصة سحابية تقدر تدخل عليها من خلال المتصفح، وتتابع حسابات منشأتك دون الحاجة إلى تثبيت برنامج على جهازك.'],
        ['q' => 'هل أقدر أدير أكثر من منشأة؟', 'a' => 'نعم، يدعم ميزان إدارة أكثر من منشأة ضمن بيئة موحدة، بحيث تقدر تتابع حسابات كل منشأة بشكل منظم.'],
        ['q' => 'كيف أبدأ استخدام ميزان؟', 'a' => 'كل اللي عليك تعبئة نموذج طلب التسجيل. فريقنا بيتواصل معك للتعرف على احتياجك وترتيب تفعيل حسابك.'],
        ['q' => 'هل يدعم ميزان ضريبة القيمة المضافة؟', 'a' => 'يوفر ميزان أدوات لتنظيم ومتابعة بيانات ضريبة القيمة المضافة على المبيعات والمشتريات، بما يساعدك في مراجعة بياناتك الضريبية.'],
    ];

    $activityTypes = \App\Support\InterestRequestOptions::ACTIVITIES;
    $teamSizes = \App\Support\InterestRequestOptions::TEAM_SIZES;
    $needOptions = \App\Support\InterestRequestOptions::NEEDS;

    $inputClass = 'h-12 w-full rounded-lg border border-input bg-card px-4 text-sm outline-none transition placeholder:text-muted-foreground/60 focus:border-primary focus:ring-4 focus:ring-primary/10';

    $seo = \App\Support\Seo\MarketingPageCatalog::findBySlug('home');
    $canonical = \App\Support\Seo\MarketingPageCatalog::canonicalUrl($seo);
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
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
        [data-mizan-nav-toggle] [data-icon-close] { display: none; }
        [data-mizan-nav-toggle][aria-expanded="true"] [data-icon-menu] { display: none; }
        [data-mizan-nav-toggle][aria-expanded="true"] [data-icon-close] { display: grid; }
    </style>
</head>
<body class="min-h-screen overflow-x-clip bg-background antialiased">
    @if (trim((string) config('seo.google_tag_manager_id')) !== '')
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ config('seo.google_tag_manager_id') }}" height="0" width="0" style="display:none;visibility:hidden" title="GTM"></iframe></noscript>
    @endif
    <header
        data-mizan-nav
        class="fixed inset-x-0 top-0 z-50 border-b border-transparent bg-transparent transition duration-300 data-[open=true]:border-border data-[open=true]:bg-background/85 data-[open=true]:backdrop-blur-lg data-[scrolled=true]:border-border data-[scrolled=true]:bg-background/85 data-[scrolled=true]:backdrop-blur-lg"
    >
        <div class="mx-auto flex h-18 max-w-7xl items-center justify-between gap-4 px-5 py-3 lg:relative lg:px-8">
            <a href="#home" aria-label="ميزان – الرئيسية">
                @include('marketing.partials.logo')
            </a>

            <nav class="hidden items-center gap-8 lg:absolute lg:left-1/2 lg:flex lg:-translate-x-1/2" aria-label="التنقل الرئيسي">
                @foreach ($navLinks as $link)
                    <a href="{{ $link['href'] }}" class="text-sm font-medium text-foreground/75 transition hover:text-primary">{{ $link['label'] }}</a>
                @endforeach
            </nav>

            <div class="hidden items-center gap-3 lg:flex">
                <x-language-switcher variant="globe" :except="['fr']" />
                <a href="{{ route('login') }}" class="px-3 text-sm font-semibold text-navy transition hover:text-primary">تسجيل الدخول</a>
                <a href="{{ $registerUrl }}" data-mizan-cta="header_request_account" class="group inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-primary px-5 text-sm font-semibold text-primary-foreground shadow-glow transition duration-300 hover:-translate-y-0.5 hover:bg-primary/90">
                    اطلب حسابك
                    @include('marketing.partials.icon', ['name' => 'arrow-left', 'class' => 'size-4 transition group-hover:-translate-x-1'])
                </a>
            </div>

            <button
                type="button"
                data-mizan-nav-toggle
                class="grid size-10 place-items-center rounded-lg border border-border bg-card lg:hidden"
                aria-label="فتح القائمة"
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

        <div data-mizan-nav-panel class="border-t border-border bg-background px-5 pb-6 pt-2 lg:hidden" hidden>
            @foreach ($navLinks as $link)
                <a href="{{ $link['href'] }}" class="block border-b border-border/60 py-4 font-display text-lg text-navy">{{ $link['label'] }}</a>
            @endforeach
            <div class="mt-4 flex justify-start">
                <x-language-switcher variant="globe" :except="['fr']" />
            </div>
            <div class="mt-5 grid grid-cols-2 gap-3">
                <a href="{{ route('login') }}" class="inline-flex h-11 w-full items-center justify-center rounded-lg border bg-card text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">تسجيل الدخول</a>
                <a href="{{ $registerUrl }}" class="group inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-primary text-sm font-semibold text-primary-foreground shadow-glow transition hover:bg-primary/90">
                    اطلب حسابك
                    @include('marketing.partials.icon', ['name' => 'arrow-left', 'class' => 'size-4'])
                </a>
            </div>
        </div>
    </header>

    <main>
        {{-- Hero --}}
        <section id="home" class="relative overflow-hidden pb-16 pt-28 lg:pb-28 lg:pt-36">
            <div class="pattern-geo absolute inset-0 mask-[radial-gradient(70%_60%_at_30%_30%,black,transparent)]" aria-hidden="true"></div>
            <div class="absolute -left-40 top-20 size-[520px] rounded-full bg-mint blur-3xl" aria-hidden="true"></div>

            <div class="relative mx-auto grid max-w-7xl items-center gap-14 px-5 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] lg:px-8">
                <div class="mizan-fade-up">
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        نظام محاسبي سحابي لإدارة منشأتك في السعودية
                    </p>
                    <h1 class="mt-5 text-4xl font-bold leading-[1.35] text-navy sm:text-5xl lg:text-[3.35rem] lg:leading-[1.3]">
                        تعرف على وضع منشأتك..
                        <br>
                        <span class="relative text-primary">
                            قبل ما تتخذ قرارك.
                            <svg viewBox="0 0 100 8" class="absolute -bottom-2 right-0 h-2 w-full" preserveAspectRatio="none" aria-hidden="true">
                                <path d="M2 6 Q50 0 98 5" class="stroke-gold" stroke-width="2.5" fill="none" stroke-linecap="round"></path>
                            </svg>
                        </span>
                    </h1>
                    <p class="mt-6 max-w-xl text-lg leading-9 text-muted-foreground">
                        من الفواتير والمصروفات إلى المبيعات والتقارير المالية، يجمع ميزان حسابات منشأتك في مكان واحد. تشوف وش لك، وش عليك، وكيف ماشية أعمالك، بدون ما تتشتت بين ملفات وأنظمة مختلفة.
                    </p>
                    <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                        <a href="#register" data-mizan-cta="hero_request_account" class="group inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow transition duration-300 hover:-translate-y-0.5 hover:bg-primary/90">
                            اطلب تفعيل حسابك
                            @include('marketing.partials.icon', ['name' => 'arrow-left', 'class' => 'size-4 transition group-hover:-translate-x-1'])
                        </a>
                        <a href="#features" data-mizan-cta="hero_learn_more" class="inline-flex h-12 items-center justify-center rounded-lg border bg-card px-6 text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">تعرّف على ميزان</a>
                    </div>
                    <div class="mt-8 flex items-center gap-3 text-sm text-muted-foreground">
                        <span class="grid size-8 place-items-center rounded-full bg-mint">
                            @include('marketing.partials.icon', ['name' => 'shield-check', 'class' => 'size-4 text-primary'])
                        </span>
                        خلّنا نتعرف على نشاطك، ونوضح لك كيف ممكن ميزان يخدم احتياج منشأتك.
                    </div>
                </div>

                <div id="register" class="relative mizan-fade-up-slow scroll-mt-28">
                    <div class="overflow-hidden rounded-xl border bg-card shadow-float">
                        <div class="flex items-center gap-3 border-b bg-muted/70 px-3 py-2" dir="ltr">
                            <div class="flex gap-1.5">
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                            </div>
                            <div class="mx-auto rounded-md bg-card px-6 py-0.5 text-[10px] text-muted-foreground">mizan.sa/register-interest</div>
                        </div>

                        <div class="relative p-5 sm:p-7">
                            <div class="absolute -left-10 top-8 size-36 rounded-full bg-mint/70 blur-2xl" aria-hidden="true"></div>
                            <div class="absolute -right-8 bottom-6 size-28 rounded-full bg-gold/20 blur-2xl" aria-hidden="true"></div>

                            <div data-mizan-contact-success class="relative flex min-h-[340px] flex-col items-center justify-center text-center" hidden>
                                <span class="grid size-16 place-items-center rounded-full bg-mint text-primary">
                                    @include('marketing.partials.icon', ['name' => 'check-circle', 'class' => 'size-8'])
                                </span>
                                <h3 class="mt-6 text-2xl font-bold text-navy">تم استلام طلبك</h3>
                                <p class="mt-3 max-w-sm leading-8 text-muted-foreground">فريق ميزان بيتواصل معك قريبًا عشان نرتب البداية المناسبة لمنشأتك.</p>
                                <button type="button" data-mizan-contact-reset class="mt-6 text-sm font-semibold text-primary underline-offset-4 hover:underline">إرسال طلب آخر</button>
                            </div>

                            <form data-mizan-contact class="relative space-y-3.5" novalidate>
                                <div>
                                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                                        ابدأ مع ميزان
                                    </p>
                                    <h2 class="mt-2 text-2xl font-bold text-navy">خلّنا نجهز لك البداية المناسبة.</h2>
                                    <p class="mt-2 text-sm leading-7 text-muted-foreground">عبّ البيانات الأساسية، وفريق ميزان يتواصل معك لفهم احتياج منشأتك وتفعيل الحساب.</p>
                                </div>

                                <div class="grid gap-4 sm:grid-cols-2">
                                    <div class="space-y-1.5">
                                        <label for="name" class="text-sm font-semibold text-navy">اسمك الكامل</label>
                                        <input id="name" name="name" type="text" class="{{ $inputClass }}" placeholder="مثال: عبدالله السبيعي" autocomplete="name">
                                        <p data-error-for="name" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label for="company" class="text-sm font-semibold text-navy">اسم المنشأة أو الشركة</label>
                                        <input id="company" name="company" type="text" class="{{ $inputClass }}" placeholder="مثال: مؤسسة الأفق التجارية" autocomplete="organization">
                                        <p data-error-for="company" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label for="phone" class="text-sm font-semibold text-navy">رقم جوالك</label>
                                        <input id="phone" name="phone" type="tel" dir="ltr" class="{{ $inputClass }} text-right" placeholder="05XXXXXXXX" autocomplete="tel">
                                        <p data-error-for="phone" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label for="email" class="text-sm font-semibold text-navy">بريد العمل الإلكتروني</label>
                                        <input id="email" name="email" type="email" dir="ltr" class="{{ $inputClass }} text-right" placeholder="name@company.sa" autocomplete="email">
                                        <p data-error-for="email" class="text-xs text-destructive" hidden role="alert"></p>
                                    </div>
                                </div>

                                <div class="space-y-1.5">
                                    <span class="text-sm font-semibold text-navy">نشاط منشأتك</span>
                                    <div data-field="activity" class="flex flex-wrap gap-2" role="radiogroup" aria-label="طبيعة نشاط المنشأة">
                                        @foreach ($activityTypes as $type)
                                            <button type="button" data-chip data-value="{{ $type }}" aria-checked="false" class="rounded-lg border border-border px-3 py-1.5 text-sm transition hover:border-primary/40">{{ $type }}</button>
                                        @endforeach
                                    </div>
                                    <p data-error-for="activity" class="text-xs text-destructive" hidden role="alert"></p>
                                </div>

                                <div class="space-y-1.5">
                                    <span class="text-sm font-semibold text-navy">عدد العاملين</span>
                                    <div data-field="size" class="flex flex-wrap gap-2" role="radiogroup" aria-label="عدد العاملين">
                                        @foreach ($teamSizes as $size)
                                            <button type="button" data-chip data-value="{{ $size }}" aria-checked="false" class="rounded-lg border border-border px-3 py-1.5 text-sm transition hover:border-primary/40">{{ $size }}</button>
                                        @endforeach
                                    </div>
                                    <p data-error-for="size" class="text-xs text-destructive" hidden role="alert"></p>
                                </div>

                                <div class="space-y-1.5">
                                    <span class="text-sm font-semibold text-navy">وش تبي ترتب أول؟</span>
                                    <div data-field="needs" data-multi="true" class="flex flex-wrap gap-2" role="group" aria-label="جانب التنظيم">
                                        @foreach ($needOptions as $need)
                                            <button type="button" data-chip data-value="{{ $need }}" aria-checked="false" class="rounded-lg border border-border px-3 py-1.5 text-sm transition hover:border-primary/40">{{ $need }}</button>
                                        @endforeach
                                    </div>
                                    <p data-error-for="needs" class="text-xs text-destructive" hidden role="alert"></p>
                                </div>

                                <button type="submit" class="group inline-flex h-12 w-full items-center justify-center gap-2 rounded-lg bg-primary font-semibold text-primary-foreground shadow-glow transition hover:-translate-y-0.5 hover:bg-primary/90">
                                    اطلب تفعيل الحساب
                                    <span class="inline-block transition group-hover:-translate-x-1" aria-hidden="true">←</span>
                                </button>
                                <p class="text-center text-xs leading-6 text-muted-foreground">نراجع طلبك ونتواصل معك خلال يوم عمل.</p>
                            </form>
                        </div>
                    </div>

                    <div class="absolute -left-3 top-1/4 z-10 hidden w-36 animate-float-slow rounded-xl border bg-navy p-3 text-navy-foreground shadow-float sm:block lg:-left-8">
                        <p class="text-[11px] text-navy-foreground/70">رد سريع</p>
                        <p class="font-display text-base font-bold text-gold">يوم عمل</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- Values / Solutions --}}
        <section id="solutions" class="border-y border-border bg-card py-20">
            <div class="mx-auto max-w-7xl px-5 lg:px-8">
                <div class="mizan-reveal mx-auto max-w-2xl text-center" data-mizan-reveal>
                    <h2 class="text-3xl font-bold text-navy sm:text-4xl">لما تكون أرقامك واضحة، قراراتك تكون أهدأ.</h2>
                    <p class="mt-4 text-lg leading-8 text-muted-foreground">إدارة المنشأة فيها تفاصيل كثيرة، لكن متابعة وضعها المالي ما المفترض تكون معقدة. ميزان يرتّب لك المعلومات المهمة ويخليها قدامك وقت ما تحتاجها.</p>
                </div>
                <div class="mt-14 grid gap-px overflow-hidden rounded-2xl border border-border bg-border sm:grid-cols-2 lg:grid-cols-4">
                    @php
                        $values = [
                            ['icon' => 'eye', 'title' => 'صورة مالية أوضح', 'desc' => 'اعرف إيراداتك ومصروفاتك والتزاماتك، وتابع وضع منشأتك من مكان واحد.'],
                            ['icon' => 'layout-grid', 'title' => 'شغل مرتب', 'desc' => 'خلّ الفواتير والقيود والمبيعات والمشتريات في نظام واحد، بدل تشتت البيانات بين أكثر من ملف.'],
                            ['icon' => 'timer', 'title' => 'متابعة أسهل', 'desc' => 'تابع العمليات المالية أولاً بأول، واعرف وش تم ووش باقي عليه متابعة.'],
                            ['icon' => 'lightbulb', 'title' => 'قرارات مبنية على أرقام', 'desc' => 'ارجع للتقارير المالية وشوف أداء منشأتك بصورة تساعدك تخطط للخطوة الجاية.'],
                        ];
                    @endphp
                    @foreach ($values as $i => $value)
                        <div class="mizan-reveal group h-full bg-card p-8 transition hover:bg-ivory" data-mizan-reveal @if ($i) data-delay="{{ $i * 90 }}" @endif>
                            <span class="grid size-12 place-items-center rounded-lg border border-gold/40 bg-ivory text-primary transition group-hover:bg-primary group-hover:text-primary-foreground">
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
                <div class="mizan-reveal max-w-2xl" data-mizan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        المميزات
                    </p>
                    <h2 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl">كل تفاصيل حساباتك، مرتبة في مكان واحد.</h2>
                    <p class="mt-4 max-w-2xl text-lg leading-8 text-muted-foreground">من تسجيل أول عملية مالية إلى مراجعة نتائج منشأتك، ميزان يجمع الأدوات اللي تحتاجها لإدارة حساباتك ومتابعة أعمالك اليومية.</p>
                </div>

                <div class="mt-14 grid gap-5 md:grid-cols-2 lg:grid-cols-6">
                    <div class="mizan-reveal lg:col-span-4 lg:row-span-2" data-mizan-reveal>
                        <div class="group relative flex h-full flex-col overflow-hidden rounded-2xl border border-navy bg-brand-gradient p-7 text-navy-foreground shadow-soft transition duration-300 hover:-translate-y-1 hover:shadow-float">
                            <div class="pattern-geo-light absolute inset-0" aria-hidden="true"></div>
                            <div class="relative">
                                <span class="grid size-11 place-items-center rounded-lg bg-navy-foreground/10 text-gold">
                                    @include('marketing.partials.icon', ['name' => 'calculator', 'class' => 'size-5'])
                                </span>
                                <p class="mt-5 text-xs font-semibold tracking-wide text-gold">المحاسبة المالية</p>
                                <h3 class="mt-2 text-xl font-bold text-navy-foreground">كل عملية مالية لها مكانها.</h3>
                                <p class="mt-2 leading-7 text-navy-foreground/75">سجّل الإيرادات والمصروفات والقيود اليومية، وتابع أرصدة الحسابات وراجع ميزان المراجعة من خلال نظام محاسبي مترابط.</p>
                            </div>
                            <div class="relative mt-6 grid flex-1 gap-3 sm:grid-cols-2">
                                <div class="rounded-xl border border-navy-foreground/10 bg-navy-foreground/5 p-4">
                                    <p class="text-xs text-navy-foreground/60">ميزان المراجعة</p>
                                    @foreach ([['الأصول', '2,480,000'], ['الخصوم', '1,120,500'], ['حقوق الملكية', '1,359,500']] as $row)
                                        <div class="mt-2.5 flex justify-between text-sm">
                                            <span>{{ $row[0] }}</span>
                                            <span class="font-semibold text-gold">{{ $row[1] }}</span>
                                        </div>
                                    @endforeach
                                    <div class="mt-3 border-t border-navy-foreground/10 pt-2 text-xs text-gold">✓ الحسابات متوازنة</div>
                                </div>
                                <div class="rounded-xl border border-navy-foreground/10 bg-navy-foreground/5 p-4">
                                    <p class="mb-2 text-xs text-navy-foreground/60">الإيرادات مقابل المصروفات</p>
                                    <div class="h-28 [&_span]:text-navy-foreground/50">
                                        @include('marketing.partials.cashflow-chart')
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mizan-reveal lg:col-span-2" data-mizan-reveal data-delay="80">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'file-text', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">إدارة الفواتير</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">فواتيرك ومستحقاتك تحت المتابعة.</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">أنشئ فواتير البيع، وتابع المدفوع منها والمتبقي، واعرف المبالغ المستحقة ومواعيد متابعتها.</p>
                            <div class="mt-6 space-y-2">
                                @foreach ([['INV-2048', 'مدفوعة'], ['INV-2047', 'مستحقة']] as $inv)
                                    <div class="flex items-center justify-between rounded-lg border bg-ivory px-3 py-2 text-xs">
                                        <span dir="ltr" class="text-muted-foreground">{{ $inv[0] }}</span>
                                        @include('marketing.partials.status-pill', ['status' => $inv[1]])
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="mizan-reveal lg:col-span-2" data-mizan-reveal data-delay="140">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'trending-up', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">إدارة المبيعات</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">من أول عملية بيع إلى متابعة الإيرادات.</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">نظّم عمليات البيع، وتابع فواتير العملاء والمبالغ المحصلة والمستحقة، وخلك على اطلاع بحركة مبيعات منشأتك.</p>
                            <div class="mt-6 flex items-end justify-between gap-3 rounded-lg border bg-ivory p-3">
                                <div>
                                    <p class="text-[11px] text-muted-foreground">مبيعات الشهر</p>
                                    <p class="font-display font-bold text-navy">{{ $sar(318400) }}</p>
                                </div>
                                @include('marketing.partials.sparkline', ['up' => true, 'class' => 'w-24'])
                            </div>
                        </div>
                    </div>

                    <div class="mizan-reveal lg:col-span-2" data-mizan-reveal>
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'shopping-bag', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">إدارة المشتريات</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">اعرف التزاماتك قبل موعد استحقاقها.</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">سجّل مشترياتك، وتابع أوامر الشراء وفواتير الموردين، واعرف المبالغ اللي عليك والمواعيد اللي تحتاج تنتبه لها.</p>
                            <div class="mt-6 space-y-2 text-xs">
                                <div class="flex justify-between border-b border-border pb-2">
                                    <span class="text-muted-foreground">أوامر شراء مفتوحة</span>
                                    <b class="text-navy">6</b>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-muted-foreground">مستحقات للموردين</span>
                                    <b class="text-navy">{{ $sar(96200) }}</b>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mizan-reveal lg:col-span-2" data-mizan-reveal data-delay="80">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'pie-chart', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">التقارير المالية</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">لا تكتفي بمعرفة الأرقام، افهم وش تعني.</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">استعرض التقارير المالية الأساسية، وقارن الإيرادات بالمصروفات، وتابع الأرباح والتدفقات النقدية وأعمار الديون.</p>
                            <div class="mt-6 flex flex-wrap gap-2">
                                @foreach (['قائمة الدخل', 'الميزانية العمومية', 'التدفقات النقدية', 'أعمار الديون'] as $report)
                                    <span class="rounded-md border bg-ivory px-2.5 py-1 text-xs text-navy">{{ $report }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="mizan-reveal md:col-span-2 lg:col-span-2" data-mizan-reveal data-delay="140">
                        <div class="group flex h-full flex-col rounded-2xl border bg-card p-7 shadow-soft transition duration-300 hover:-translate-y-1 hover:border-primary/30 hover:shadow-float">
                            <span class="grid size-11 place-items-center rounded-lg bg-mint text-primary">
                                @include('marketing.partials.icon', ['name' => 'percent', 'class' => 'size-5'])
                            </span>
                            <p class="mt-5 text-xs font-semibold tracking-wide text-primary">إدارة الضرائب</p>
                            <h3 class="mt-2 text-xl font-bold text-navy">بياناتك الضريبية في مكان واحد.</h3>
                            <p class="mt-2 leading-7 text-muted-foreground">تابع ضريبة القيمة المضافة على المبيعات والمشتريات، وراجع ضريبة المدخلات والمخرجات ضمن سجلاتك المالية.</p>
                            <div class="mt-6 grid grid-cols-2 gap-2 text-center text-xs">
                                <div class="rounded-lg bg-mint p-2.5">
                                    <p class="text-muted-foreground">ضريبة المخرجات</p>
                                    <b class="text-primary">48,120</b>
                                </div>
                                <div class="rounded-lg border border-gold/40 bg-ivory p-2.5">
                                    <p class="text-muted-foreground">ضريبة المدخلات</p>
                                    <b class="text-navy">21,540</b>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Showcase --}}
        <section class="relative overflow-hidden bg-navy py-24 text-navy-foreground" data-mizan-showcase>
            <div class="pattern-geo-light absolute inset-0 mask-[linear-gradient(to_bottom,black,transparent)]" aria-hidden="true"></div>
            <div class="relative mx-auto max-w-6xl px-5 lg:px-8">
                <div class="mizan-reveal mx-auto max-w-2xl text-center" data-mizan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-gold">
                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        جولة في المنصة
                    </p>
                    <h2 class="mt-4 text-3xl font-bold leading-snug sm:text-4xl">خلّنا نوريك كيف تبدو حساباتك لما تكون مرتبة.</h2>
                    <p class="mx-auto mt-4 max-w-2xl text-lg leading-8 text-navy-foreground/75">واجهة واحدة تجمع أهم المعلومات المالية، وتخليك تنتقل بين حساباتك وفواتيرك وتقاريرك بدون ما تضيع وقتك في البحث.</p>
                </div>

                <div class="mx-auto mt-10 flex max-w-full gap-1 overflow-x-auto rounded-xl border border-navy-foreground/10 bg-navy-foreground/5 p-1 sm:w-fit" role="tablist" aria-label="شاشات المنصة">
                    @php
                        $showcaseTabs = [
                            ['label' => 'لوحة التحكم', 'url' => 'app.mizan.sa/dashboard', 'screen' => 'screen-dashboard'],
                            ['label' => 'دفتر اليومية', 'url' => 'app.mizan.sa/journal', 'screen' => 'screen-journal'],
                            ['label' => 'الفواتير', 'url' => 'app.mizan.sa/invoices', 'screen' => 'screen-invoices'],
                            ['label' => 'التقارير المالية', 'url' => 'app.mizan.sa/reports', 'screen' => 'screen-reports'],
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

                <div class="mizan-reveal mt-8 text-foreground" data-mizan-reveal>
                    <div class="overflow-hidden rounded-xl border border-border bg-card shadow-float">
                        <div class="flex items-center gap-3 border-b bg-muted/70 px-3 py-2" dir="ltr">
                            <div class="flex gap-1.5">
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                                <i class="size-2.5 rounded-full bg-border" aria-hidden="true"></i>
                            </div>
                            <div data-showcase-url class="mx-auto rounded-md bg-card px-6 py-0.5 text-[10px] text-muted-foreground">app.mizan.sa/dashboard</div>
                        </div>
                        @foreach ($showcaseTabs as $i => $tab)
                            <div data-showcase-panel class="h-[380px] sm:h-[480px]" @if ($i > 0) hidden @endif>
                                @include('marketing.partials.'.$tab['screen'])
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        {{-- How --}}
        <section id="how" class="py-24">
            <div class="mx-auto max-w-6xl px-5 lg:px-8">
                <div class="mizan-reveal text-center" data-mizan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        كيف يعمل
                    </p>
                    <h2 class="mt-4 text-3xl font-bold text-navy sm:text-4xl">البداية أبسط مما تتوقع.</h2>
                    <p class="mx-auto mt-4 max-w-2xl text-lg leading-8 text-muted-foreground">ما تحتاج تغيّر طريقة شغلك بالكامل. نبدأ بفهم احتياج منشأتك، ونساعدك في تجهيز النظام، وبعدها تقدر تدير حساباتك من مكان واحد.</p>
                </div>
                <div class="relative mt-16 grid gap-10 md:grid-cols-3 md:gap-8">
                    <div class="absolute inset-x-[16%] top-8 hidden h-px bg-linear-to-l from-primary via-gold to-primary md:block" aria-hidden="true"></div>
                    <div class="absolute bottom-8 right-8 top-8 w-px bg-linear-to-b from-primary via-gold to-primary md:hidden" aria-hidden="true"></div>
                    @php
                        $steps = [
                            ['n' => '01', 't' => 'عرّفنا على منشأتك', 'd' => 'شاركنا بيانات نشاطك واحتياجك، عشان نجهز لك البداية المناسبة.'],
                            ['n' => '02', 't' => 'جهّز حساباتك', 'd' => 'رتّب بيانات منشأتك وحساباتها، وابدأ بإدارة فواتيرك وعملياتك المالية من ميزان.'],
                            ['n' => '03', 't' => 'تابع أعمالك', 'd' => 'راجع تقاريرك، وتابع مستحقاتك، وخلّ أرقام منشأتك حاضرة وقت ما تحتاجها.'],
                        ];
                    @endphp
                    @foreach ($steps as $i => $step)
                        <div class="mizan-reveal relative flex gap-5 md:flex-col md:items-center md:text-center" data-mizan-reveal @if ($i) data-delay="{{ $i * 150 }}" @endif>
                            <span class="relative z-10 grid size-16 shrink-0 rotate-45 place-items-center rounded-xl border-2 border-primary bg-background shadow-soft">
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
                    <div class="mizan-reveal relative" data-mizan-reveal>
                        <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                            <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                            صُنع للسوق السعودي
                        </p>
                        <h2 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl">نفهم طبيعة أعمالك في السعودية.</h2>
                        <p class="mt-5 text-lg leading-9 text-muted-foreground">كل منشأة لها طريقة عملها والتزاماتها. عشان كذا صُمم ميزان ليكون مناسباً لبيئة الأعمال في المملكة، بواجهة عربية وبيانات مالية منظمة تساعدك في متابعة نشاطك.</p>
                        <div class="mt-8 inline-flex items-center gap-3 rounded-xl border border-gold/50 bg-card px-5 py-4 shadow-soft">
                            <span class="font-display text-3xl font-bold text-gold">ر.س</span>
                            <span class="text-sm text-muted-foreground">بالريال السعودي<br>تابع حساباتك وتقاريرك بكل وضوح</span>
                        </div>
                    </div>
                    <div class="relative grid gap-3 sm:grid-cols-2">
                        @php
                            $saudiItems = [
                                ['icon' => 'coins', 'title' => 'بالريال السعودي', 'desc' => 'تابع حساباتك وتقاريرك بالريال السعودي، بكل وضوح.', 'wide' => false],
                                ['icon' => 'workflow', 'title' => 'تنظيم مالي متكامل', 'desc' => 'سجّل القيود والمقبوضات والمدفوعات، وتابع حركة حساباتك من مكان واحد.', 'wide' => false],
                                ['icon' => 'percent', 'title' => 'متابعة ضريبة القيمة المضافة', 'desc' => 'نظّم بيانات ضريبة القيمة المضافة على عمليات البيع والشراء.', 'wide' => false],
                                ['icon' => 'building', 'title' => 'إدارة أكثر من منشأة', 'desc' => 'تابع حسابات شركاتك ومنشآتك وفروعك من خلال بيئة عمل موحدة.', 'wide' => false],
                                ['icon' => 'languages', 'title' => 'واجهة عربية من البداية', 'desc' => 'تجربة استخدام عربية واضحة، مصممة لتناسب طريقة عملك، وليست مجرد ترجمة لواجهة أجنبية.', 'wide' => true],
                            ];
                        @endphp
                        @foreach ($saudiItems as $i => $item)
                            <div class="mizan-reveal {{ $item['wide'] ? 'sm:col-span-2' : '' }}" data-mizan-reveal @if ($i) data-delay="{{ $i * 70 }}" @endif>
                                <div class="flex h-full gap-4 rounded-xl border border-border bg-card p-5 transition hover:border-primary/40 hover:shadow-soft">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-navy text-gold">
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
                <div class="mizan-reveal relative mx-auto max-w-3xl" data-mizan-reveal>
                    <h2 class="text-3xl font-bold leading-snug sm:text-5xl sm:leading-tight">ابدأ وأنت عارف وضع منشأتك.</h2>
                    <p class="mx-auto mt-6 max-w-xl text-lg leading-9 text-navy-foreground/80">الحسابات المرتبة تعطيك صورة أوضح عن أعمالك. تعرّف على ميزان، وشوف كيف ممكن يساعدك في تنظيم حسابات منشأتك ومتابعة تفاصيلها اليومية.</p>
                    <a href="#register" class="group mt-9 inline-flex h-14 items-center justify-center gap-2 rounded-lg bg-gold px-9 text-base font-semibold text-navy transition duration-300 hover:-translate-y-0.5 hover:bg-gold/90">
                        تعرّف على ميزان واطلب حسابك
                        @include('marketing.partials.icon', ['name' => 'arrow-left', 'class' => 'size-4 transition group-hover:-translate-x-1'])
                    </a>
                    <p class="mt-5 text-sm text-navy-foreground/65">شاركنا بيانات منشأتك، وفريقنا يساعدك في الخطوات الأولى.</p>
                </div>
            </div>
        </section>

        {{-- FAQ --}}
        <section id="faq" class="py-20">
            <div class="mx-auto max-w-3xl px-5 lg:px-8">
                <div class="mizan-reveal text-center" data-mizan-reveal>
                    <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                        <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                        الأسئلة الشائعة
                    </p>
                    <h2 class="mt-4 text-3xl font-bold text-navy sm:text-4xl">عندك استفسار عن ميزان؟</h2>
                    <p class="mx-auto mt-4 max-w-xl text-lg leading-8 text-muted-foreground">جمعنا لك إجابات عن الأسئلة اللي ممكن تخطر ببالك قبل البدء.</p>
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
                <div class="mizan-reveal grid overflow-hidden rounded-2xl border border-border bg-card shadow-float lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]" data-mizan-reveal>
                    <div class="p-8 sm:p-12">
                        <p class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-primary">
                            <span class="size-1.5 rotate-45 bg-gold" aria-hidden="true"></span>
                            تواصل معنا
                        </p>
                        <h2 class="mt-4 text-3xl font-bold text-navy sm:text-4xl">عندك سؤال؟ خلّنا نساعدك.</h2>
                        <p class="mt-4 max-w-xl text-lg leading-8 text-muted-foreground">إذا تبي تعرف أكثر عن ميزان، أو عندك استفسار عن إمكانياته ومدى مناسبته لنشاطك، فريقنا يسعده يتواصل معك.</p>
                        <a href="#register" class="group mt-8 inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow transition hover:-translate-y-0.5 hover:bg-primary/90">
                            اطلب تفعيل حسابك
                            @include('marketing.partials.icon', ['name' => 'arrow-left', 'class' => 'size-4 transition group-hover:-translate-x-1'])
                        </a>
                    </div>
                    <aside class="relative overflow-hidden bg-brand-gradient p-8 text-navy-foreground sm:p-10">
                        <div class="pattern-geo-light absolute inset-0" aria-hidden="true"></div>
                        <div class="relative">
                            <p class="text-xs font-semibold tracking-[0.25em] text-gold">تواصل مباشر</p>
                            <ul class="mt-8 space-y-5 text-sm">
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'phone', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <div>
                                        <p class="text-xs text-navy-foreground/60">اتصل بنا</p>
                                        <span dir="ltr">920000000</span>
                                    </div>
                                </li>
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'mail', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <div>
                                        <p class="text-xs text-navy-foreground/60">راسلنا عبر البريد</p>
                                        <span dir="ltr">hello@mizan.sa</span>
                                    </div>
                                </li>
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'map-pin', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <span>الرياض، المملكة العربية السعودية</span>
                                </li>
                                <li class="flex items-center gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-lg border border-navy-foreground/15 bg-navy-foreground/5">
                                        @include('marketing.partials.icon', ['name' => 'clock', 'class' => 'size-4 text-gold'])
                                    </span>
                                    <span>الأحد – الخميس، 9 صباحاً – 6 مساءً</span>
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
                <p class="mt-5 max-w-sm leading-7 text-navy-foreground/65">ميزان نظام محاسبي سحابي يساعد المنشآت في السعودية على تنظيم حساباتها، وإدارة فواتيرها، ومتابعة عملياتها المالية من مكان واحد.</p>
                <p class="mt-6 font-display text-gold">ميزان.. لأن كل رقم له أهميته.</p>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-gold">روابط سريعة</h3>
                <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                    @foreach ($navLinks as $link)
                        <li><a href="{{ $link['href'] }}" class="transition hover:text-navy-foreground">{{ $link['label'] }}</a></li>
                    @endforeach
                </ul>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-gold">المنتج</h3>
                <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                    <li><a href="{{ route('marketing.accounting-software') }}" class="transition hover:text-navy-foreground">برنامج محاسبة</a></li>
                    <li><a href="{{ route('marketing.invoicing') }}" class="transition hover:text-navy-foreground">إدارة الفواتير</a></li>
                    <li><a href="{{ route('marketing.sales-and-purchases') }}" class="transition hover:text-navy-foreground">المبيعات والمشتريات</a></li>
                    <li><a href="{{ route('marketing.financial-reports') }}" class="transition hover:text-navy-foreground">التقارير المالية</a></li>
                    <li><a href="{{ route('marketing.vat-management') }}" class="transition hover:text-navy-foreground">ضريبة القيمة المضافة</a></li>
                    <li><a href="{{ route('marketing.multi-company-accounting') }}" class="transition hover:text-navy-foreground">متعدد المنشآت</a></li>
                </ul>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-gold">التواصل</h3>
                <ul class="mt-5 space-y-3 text-sm text-navy-foreground/70">
                    <li dir="ltr" class="text-right">hello@mizan.sa</li>
                    <li dir="ltr" class="text-right">920000000</li>
                    <li>الرياض، السعودية</li>
                </ul>
                <div class="mt-6 flex gap-2">
                    @foreach ([['linkedin', 'لينكدإن'], ['instagram', 'إنستغرام'], ['youtube', 'يوتيوب']] as $social)
                        <a href="#home" aria-label="{{ $social[1] }}" class="grid size-9 place-items-center rounded-lg border border-navy-foreground/15 transition hover:border-gold hover:text-gold">
                            @include('marketing.partials.icon', ['name' => $social[0], 'class' => 'size-4'])
                        </a>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="border-t border-navy-foreground/10">
            <div class="mx-auto flex max-w-7xl flex-col gap-3 px-5 py-6 text-xs text-navy-foreground/55 sm:flex-row sm:items-center sm:justify-between lg:px-8">
                <p>© {{ date('Y') }} ميزان. جميع الحقوق محفوظة.</p>
                <div class="flex gap-5">
                    <a href="#home" class="transition hover:text-navy-foreground">سياسة الخصوصية</a>
                    <a href="#home" class="transition hover:text-navy-foreground">الشروط والأحكام</a>
                </div>
            </div>
        </div>
    </footer>
</body>
</html>