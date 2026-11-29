@php
    $related = $related ?? [
        ['route' => 'marketing.accounting-software', 'label' => 'برنامج محاسبة للشركات'],
        ['route' => 'marketing.invoicing', 'label' => 'إدارة الفواتير'],
        ['route' => 'marketing.financial-reports', 'label' => 'التقارير المالية'],
        ['route' => 'marketing.sales-and-purchases', 'label' => 'المبيعات والمشتريات'],
        ['route' => 'marketing.vat-management', 'label' => 'ضريبة القيمة المضافة'],
        ['route' => 'marketing.multi-company-accounting', 'label' => 'متعدد المنشآت'],
    ];
    $currentRoute = $currentRoute ?? null;
@endphp
<section class="border-t border-border bg-card py-14">
    <div class="mx-auto max-w-5xl px-5 lg:px-8">
        <h2 class="text-xl font-bold text-navy">مواضيع ذات صلة</h2>
        <ul class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($related as $item)
                @if ($currentRoute !== $item['route'])
                    <li>
                        <a href="{{ route($item['route']) }}" class="block rounded-xl border border-border bg-background px-4 py-3 text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">
                            {{ $item['label'] }}
                        </a>
                    </li>
                @endif
            @endforeach
            <li>
                <a href="{{ route('home') }}" class="block rounded-xl border border-border bg-background px-4 py-3 text-sm font-semibold text-navy transition hover:border-primary/40 hover:text-primary">
                    الصفحة الرئيسية لميزان
                </a>
            </li>
        </ul>
    </div>
</section>
