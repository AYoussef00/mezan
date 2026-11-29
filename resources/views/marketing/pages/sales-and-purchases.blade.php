@extends('marketing.layouts.landing')

@section('content')
<section class="relative overflow-hidden pb-12 pt-10">
    <div class="relative mx-auto max-w-4xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">المبيعات والمشتريات</p>
        <h1 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $seo['h1'] }}</h1>
        <p class="mt-6 text-lg leading-9 text-muted-foreground">
            حركة البيع والشراء هي نبض كثير من المنشآت. ميزان يساعدك تنظّم عمليات البيع ومتابعة إيرادات العملاء، وتسجّل المشتريات والتزامات الموردين قبل مواعيد استحقاقها.
        </p>
        <a href="{{ $registerUrl }}" data-mizan-cta="sales_purchases_hero" class="mt-8 inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">اطلب تفعيل حسابك</a>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8 grid gap-12 lg:grid-cols-2">
        <div>
            <h2 class="text-2xl font-bold text-navy">إدارة المبيعات</h2>
            <ul class="mt-4 space-y-3 leading-8 text-muted-foreground">
                <li>تنظيم عمليات البيع وربطها بفواتير العملاء.</li>
                <li>متابعة المبالغ المحصلة والمستحقة.</li>
                <li>الاطلاع على حركة مبيعات منشأتك بصورة أوضح.</li>
            </ul>
        </div>
        <div>
            <h2 class="text-2xl font-bold text-navy">إدارة المشتريات</h2>
            <ul class="mt-4 space-y-3 leading-8 text-muted-foreground">
                <li>تسجيل المشتريات وأوامر الشراء وفواتير الموردين.</li>
                <li>معرفة المبالغ اللي عليك والمواعيد اللي تحتاج تنتبه لها.</li>
                <li>تقليل مفاجآت الالتزامات قصيرة الأجل.</li>
            </ul>
        </div>
    </div>
    <div class="mx-auto mt-10 max-w-4xl px-5 lg:px-8">
        <p class="leading-8 text-muted-foreground">لما تنربط المبيعات والمشتريات بالحسابات، تصير <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.financial-reports') }}">التقارير المالية</a> أقرب للواقع التشغيلي، وتسهّل <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.vat-management') }}">مراجعة بيانات ضريبة القيمة المضافة</a> على عمليات البيع والشراء.</p>
    </div>
</section>

@include('marketing.partials.landing-cta')
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.sales-and-purchases'])
@endsection
