@extends('marketing.layouts.landing')

@section('content')
<section class="relative overflow-hidden pb-12 pt-10">
    <div class="relative mx-auto max-w-4xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">متعدد المنشآت</p>
        <h1 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $seo['h1'] }}</h1>
        <p class="mt-6 text-lg leading-9 text-muted-foreground">
            لما تدير أكثر من شركة أو فرع، تشتت الحسابات بين أنظمة مختلفة يزيد الضغط ويضعف وضوح الصورة. ميزان يدعم إدارة أكثر من منشأة ضمن بيئة موحدة.
        </p>
        <a href="{{ $registerUrl }}" data-mezan-cta="multi_company_hero" class="mt-8 inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">اطلب تفعيل حسابك</a>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8 space-y-8">
        <h2 class="text-2xl font-bold text-navy">لما يكون عندك أكثر من كيان</h2>
        <p class="leading-8 text-muted-foreground">أصحاب المجموعات والمنشآت متعددة الفروع يحتاجون يتابعون حسابات كل منشأة بشكل منظم، مع القدرة على الانتقال بين الكيانات بدون إعادة بناء طريقة العمل من الصفر.</p>
        <div class="grid gap-5 sm:grid-cols-3">
            <div class="rounded-2xl border border-border bg-background p-5">
                <h3 class="font-bold text-navy">بيئة عمل موحدة</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">واجهة واحدة لأدوات المحاسبة والفواتير والتقارير.</p>
            </div>
            <div class="rounded-2xl border border-border bg-background p-5">
                <h3 class="font-bold text-navy">تنظيم لكل منشأة</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">تابع حسابات كل منشأة بصورة مرتبة ومستقلة في السجلات.</p>
            </div>
            <div class="rounded-2xl border border-border bg-background p-5">
                <h3 class="font-bold text-navy">نفس وضوح الأرقام</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">القرارات تبقى مبنية على تقارير وحركة مالية واضحة لكل كيان.</p>
            </div>
        </div>
        <p class="leading-8 text-muted-foreground">ابدأ من فهم احتياج منشأتك عبر <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.accounting-software') }}">صفحة برنامج المحاسبة</a>، أو ارجع لـ <a class="font-semibold text-primary hover:underline" href="{{ route('home') }}">الصفحة الرئيسية</a> لطلب تفعيل الحساب.</p>
    </div>
</section>

@include('marketing.partials.landing-cta')
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.multi-company-accounting'])
@endsection
