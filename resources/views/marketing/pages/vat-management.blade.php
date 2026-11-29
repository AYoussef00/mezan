@extends('marketing.layouts.landing')

@section('content')
<section class="relative overflow-hidden pb-12 pt-10">
    <div class="relative mx-auto max-w-4xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">ضريبة القيمة المضافة</p>
        <h1 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $seo['h1'] }}</h1>
        <p class="mt-6 text-lg leading-9 text-muted-foreground">
            متابعة ضريبة القيمة المضافة تبدأ من سجلات واضحة للمبيعات والمشتريات. ميزان يوفّر أدوات لتنظيم ومتابعة بيانات الضريبة على عملياتك ضمن سجلاتك المالية.
        </p>
        <a href="{{ $registerUrl }}" data-mizan-cta="vat_hero" class="mt-8 inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">اطلب تفعيل حسابك</a>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8 space-y-8">
        <div>
            <h2 class="text-2xl font-bold text-navy">وش تقدر تتابع داخل ميزان؟</h2>
            <ul class="mt-4 space-y-3 leading-8 text-muted-foreground">
                <li>ضريبة القيمة المضافة على المبيعات والمشتريات.</li>
                <li>مراجعة ضريبة المدخلات والمخرجات ضمن السجلات.</li>
                <li>الرجوع للبيانات عند تجهيز المراجعات الداخلية أو العمل مع مستشارك.</li>
            </ul>
        </div>
        <div class="rounded-2xl border border-gold/40 bg-ivory p-6">
            <h3 class="font-bold text-navy">تنويه مهم</h3>
            <p class="mt-2 text-sm leading-7 text-muted-foreground">
                هذه الصفحة تصف إمكانيات تنظيم ومتابعة البيانات الضريبية داخل النظام. لا تقدّم ميزان هنا على أنه معتمد أو مصدّق من هيئة الزكاة والضريبة والجمارك، ولا تستبدل هذه الأدوات الاستشارة المتخصصة أو الالتزامات النظامية للمنشأة. للتعليمات الرسمية راجع مصادر الهيئة ذات العلاقة.
            </p>
        </div>
        <p class="leading-8 text-muted-foreground">جودة بيانات الضريبة تعتمد على انتظام تسجيل <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.sales-and-purchases') }}">المبيعات والمشتريات</a> و<a class="font-semibold text-primary hover:underline" href="{{ route('marketing.invoicing') }}">الفواتير</a>.</p>
    </div>
</section>

@include('marketing.partials.landing-cta', ['ctaTitle' => 'رتّب بياناتك الضريبية ضمن سجلاتك المالية.'])
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.vat-management'])
@endsection
