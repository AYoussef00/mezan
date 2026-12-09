@extends('marketing.layouts.landing')

@section('content')
<section class="relative overflow-hidden pb-12 pt-10">
    <div class="pattern-geo absolute inset-0 mask-[radial-gradient(70%_60%_at_30%_30%,black,transparent)]" aria-hidden="true"></div>
    <div class="relative mx-auto max-w-4xl px-5 lg:px-8">
        <p class="text-xs font-semibold tracking-wide text-primary">برنامج محاسبة · السعودية</p>
        <h1 class="mt-4 text-3xl font-bold leading-snug text-navy sm:text-4xl lg:text-5xl">{{ $seo['h1'] }}</h1>
        <p class="mt-6 text-lg leading-9 text-muted-foreground">
            إدارة المنشأة تحتاج أرقاماً واضحة قبل أي قرار. ميزان نظام محاسبي سحابي يجمع حسابات منشأتك وفواتيرها وعملياتها المالية في مكان واحد، عشان تشوف وش لك ووش عليك بدون تشتت بين ملفات وأنظمة مختلفة.
        </p>
        <div class="mt-8 flex flex-col gap-3 sm:flex-row">
            <a href="{{ $registerUrl }}" data-mezan-cta="accounting_software_hero" class="inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-glow">اطلب تفعيل حسابك</a>
            <a href="{{ route('home') }}#features" class="inline-flex h-12 items-center justify-center rounded-lg border bg-card px-6 text-sm font-semibold text-navy">تعرّف على إمكانيات ميزان</a>
        </div>
    </div>
</section>

<section class="border-y border-border bg-card py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8">
        <h2 class="text-2xl font-bold text-navy">ليش المنشآت تبحث عن برنامج محاسبة سحابي؟</h2>
        <p class="mt-4 leading-8 text-muted-foreground">لما تكون الحسابات موزعة بين إكسل وبرامج متفرقة، يصعب متابعة الإيرادات والمصروفات والمستحقات في الوقت المناسب. النظام السحابي يخليك تدخل من المتصفح، وتراجع وضع منشأتك من أي مكان مناسب لشغلك.</p>
        <div class="mt-10 grid gap-6 sm:grid-cols-2">
            <div class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">حسابات مرتبة يومياً</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">سجّل القيود والإيرادات والمصروفات، وتابع أرصدة الحسابات وميزان المراجعة ضمن نظام محاسبي مترابط.</p>
            </div>
            <div class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">مناسب للمنشآت الصغيرة والمتوسطة</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">سواء كنت تدير مؤسسة ناشئة أو شركة بعدة فروع، تقدر تبدأ بتنظيم الجانب المالي الأهم بالنسبة لك أولاً.</p>
            </div>
            <div class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">بالريال السعودي وواجهة عربية</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">تجربة استخدام عربية واضحة، مع متابعة الحسابات والتقارير بالريال السعودي.</p>
            </div>
            <div class="rounded-2xl border border-border bg-background p-6">
                <h3 class="font-bold text-navy">من الفاتورة إلى التقرير</h3>
                <p class="mt-2 text-sm leading-7 text-muted-foreground">اربط حركة البيع والشراء بالتقارير المالية، عشان القرارات تعتمد على أرقام محدّثة.</p>
            </div>
        </div>
    </div>
</section>

<section class="py-16">
    <div class="mx-auto max-w-4xl px-5 lg:px-8">
        <h2 class="text-2xl font-bold text-navy">وش يغطي ميزان في إدارة الحسابات؟</h2>
        <ul class="mt-6 space-y-4 text-muted-foreground leading-8">
            <li><a class="font-semibold text-primary hover:underline" href="{{ route('marketing.invoicing') }}">إدارة الفواتير والمستحقات</a> — إنشاء فواتير البيع ومتابعة المدفوع والمتبقي.</li>
            <li><a class="font-semibold text-primary hover:underline" href="{{ route('marketing.sales-and-purchases') }}">المبيعات والمشتريات</a> — تنظيم حركة العملاء والموردين والالتزامات.</li>
            <li><a class="font-semibold text-primary hover:underline" href="{{ route('marketing.financial-reports') }}">التقارير المالية</a> — قائمة الدخل، التدفقات النقدية، وأعمار الديون.</li>
            <li><a class="font-semibold text-primary hover:underline" href="{{ route('marketing.vat-management') }}">متابعة ضريبة القيمة المضافة</a> — تنظيم ضريبة المدخلات والمخرجات ضمن السجلات.</li>
            <li><a class="font-semibold text-primary hover:underline" href="{{ route('marketing.multi-company-accounting') }}">إدارة أكثر من منشأة</a> — بيئة موحدة للشركات والفروع.</li>
        </ul>
        <p class="mt-8 rounded-xl border border-border bg-mint/40 p-5 text-sm leading-7 text-navy">ميزان ما يعدّ بديلاً عن مستشارك الضريبي أو المحاسبي. هدفه يوفّر لك بيانات مرتبة تساعدك تراجع وضع منشأتك وتتواصل مع فريقك أو مستشارك بصورة أوضح.</p>
    </div>
</section>

@include('marketing.partials.landing-cta')
@include('marketing.partials.landing-related', ['currentRoute' => 'marketing.accounting-software'])
@endsection
