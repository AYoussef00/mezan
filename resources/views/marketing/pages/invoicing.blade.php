@extends('marketing.layouts.landing')

@section('content')
<section class="relative overflow-hidden pb-12 pt-10">
    <div class="relative mx-auto max-w-4xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">إدارة الفواتير</p>
        <h1 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $seo['h1'] }}</h1>
        <p class="mt-6 text-lg leading-9 text-muted-foreground">
            المستحقات اللي ما تنراجع في وقتها تأثر على السيولة وعلى علاقة المنشأة مع عملائها. ميزان يساعدك تنشئ فواتير البيع وتتابع حالة كل مستحق: المدفوع، المستحق، والمتأخر.
        </p>
        <a href="{{ $registerUrl }}" data-mizan-cta="invoicing_hero" class="mt-8 inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">اطلب تفعيل حسابك</a>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8 space-y-10">
        <div>
            <h2 class="text-2xl font-bold text-navy">المشكلة اللي تواجهها كثير من المنشآت</h2>
            <p class="mt-4 leading-8 text-muted-foreground">لما تكون الفواتير في ملفات منفصلة أو رسائل متفرقة، يصعب تعرف بسرعة كم باقي لك عند العملاء، ووش الفواتير اللي تحتاج متابعة هذا الأسبوع.</p>
        </div>
        <div>
            <h2 class="text-2xl font-bold text-navy">كيف يساعدك ميزان؟</h2>
            <ul class="mt-4 space-y-3 leading-8 text-muted-foreground">
                <li>إنشاء فواتير البيع وربطها بعملائك.</li>
                <li>متابعة حالة الفاتورة: مدفوعة، مستحقة، أو متأخرة.</li>
                <li>معرفة إجمالي المستحقات القائمة في نظرة سريعة.</li>
                <li>ربط حركة الفوترة بالحسابات والتقارير المالية.</li>
            </ul>
        </div>
        <div class="rounded-2xl border border-border bg-background p-6">
            <h3 class="font-bold text-navy">مثال على الاستخدام اليومي</h3>
            <p class="mt-2 text-sm leading-7 text-muted-foreground">تصدر فاتورة لعميل، تسجّل التحصيل لما يوصلك المبلغ، وتراجع قائمة الفواتير اللي لسا عليها رصيد — بدون ما ترجع تبحث في الإيميل أو الجداول اليدوية.</p>
        </div>
        <p class="text-sm leading-7 text-muted-foreground">للصورة الأوسع عن النظام المحاسبي، راجع صفحة <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.accounting-software') }}">برنامج محاسبة للشركات</a> أو <a class="font-semibold text-primary hover:underline" href="{{ route('marketing.sales-and-purchases') }}">إدارة المبيعات والمشتريات</a>.</p>
    </div>
</section>

@include('marketing.partials.landing-cta', ['ctaTitle' => 'رتّب فواتيرك ومستحقاتك من مكان واحد.'])
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.invoicing'])
@endsection
