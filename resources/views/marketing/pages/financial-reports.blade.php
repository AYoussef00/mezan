@extends('marketing.layouts.landing')

@section('content')
<section class="relative overflow-hidden pb-12 pt-10">
    <div class="relative mx-auto max-w-4xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">التقارير المالية</p>
        <h1 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $seo['h1'] }}</h1>
        <p class="mt-6 text-lg leading-9 text-muted-foreground">
            الأرقام لوحدها ما تكفي. تحتاج تقارير تبين الأداء والاتجاهات: الإيرادات مقابل المصروفات، صافي الربح، والتدفقات النقدية، وأعمار الديون.
        </p>
        <a href="{{ $registerUrl }}" data-mizan-cta="reports_hero" class="mt-8 inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">اطلب تفعيل حسابك</a>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8">
        <h2 class="text-2xl font-bold text-navy">تقارير تساعدك تخطط للخطوة الجاية</h2>
        <div class="mt-8 grid gap-5 sm:grid-cols-2">
            <article class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">قائمة الدخل</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">قارن الإيرادات بالمصروفات وافهم نتيجة الفترة بوضوح.</p>
            </article>
            <article class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">التدفقات النقدية</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">تابع النقد الداخل والخارج عشان السيولة ما تفاجئك.</p>
            </article>
            <article class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">أعمار الديون</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">اعرف المستحقات حسب عمرها، ورتّب أولويات المتابعة.</p>
            </article>
            <article class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">الميزانية العمومية</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">صورة عن الأصول والخصوم وحقوق الملكية في لحظة زمنية.</p>
            </article>
        </div>
        <p class="mt-8 leading-8 text-muted-foreground">التقارير تكون أوضح لما تكون العمليات اليومية مسجّلة بشكل منتظم — من <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.invoicing') }}">الفواتير</a> إلى <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.sales-and-purchases') }}">المبيعات والمشتريات</a>.</p>
    </div>
</section>

@include('marketing.partials.landing-cta', ['ctaTitle' => 'خلّ تقاريرك حاضرة وقت القرار.'])
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.financial-reports'])
@endsection
