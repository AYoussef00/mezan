@php
    $nav = ['layout-dashboard', 'book-open', 'file-text', 'shopping-cart', 'receipt', 'bar-chart', 'settings'];
    $rows = [
        ['d' => '12/08', 'acc' => 'النقدية في البنك', 'desc' => 'تحصيل فاتورة INV-2041', 'dr' => 18450, 'cr' => 0],
        ['d' => '12/08', 'acc' => 'العملاء – مؤسسة الأفق', 'desc' => 'تحصيل فاتورة INV-2041', 'dr' => 0, 'cr' => 18450],
        ['d' => '11/08', 'acc' => 'مصروف الإيجار', 'desc' => 'إيجار المستودع – أغسطس', 'dr' => 9500, 'cr' => 0],
        ['d' => '11/08', 'acc' => 'النقدية في البنك', 'desc' => 'إيجار المستودع – أغسطس', 'dr' => 0, 'cr' => 9500],
        ['d' => '10/08', 'acc' => 'المشتريات', 'desc' => 'توريد مواد – شركة البناء', 'dr' => 26800, 'cr' => 0],
        ['d' => '10/08', 'acc' => 'ضريبة القيمة المضافة – مدخلات', 'desc' => 'توريد مواد – شركة البناء', 'dr' => 4020, 'cr' => 0],
        ['d' => '10/08', 'acc' => 'الموردون', 'desc' => 'توريد مواد – شركة البناء', 'dr' => 0, 'cr' => 30820],
    ];
@endphp

<div class="flex h-full bg-ivory text-start">
    <aside class="hidden w-14 shrink-0 flex-col items-center gap-3 bg-navy py-4 sm:flex">
        <div class="mb-2 grid size-8 place-items-center rounded-lg bg-primary font-display text-sm font-bold text-primary-foreground">م</div>
        @foreach ($nav as $i => $icon)
            <span @class(['grid size-8 place-items-center rounded-lg text-navy-foreground/50', $i === 1 ? 'bg-navy-foreground/10 text-gold' : null])>
                @include('marketing.partials.icon', ['name' => $icon, 'class' => 'size-4'])
            </span>
        @endforeach
    </aside>
    <div class="min-w-0 flex-1 p-3 sm:p-4">
        @include('marketing.partials.top-bar', ['title' => 'دفتر اليومية العامة'])
        <div class="overflow-hidden rounded-lg border bg-card text-[10px] sm:text-[11px]">
            <div class="grid grid-cols-[44px_1.3fr_1.4fr_72px_72px] gap-2 bg-muted px-3 py-2 font-semibold text-navy">
                <span>التاريخ</span><span>الحساب</span><span class="hidden sm:block">البيان</span><span class="sm:hidden"></span><span>مدين</span><span>دائن</span>
            </div>
            @foreach ($rows as $r)
                <div class="grid grid-cols-[44px_1.3fr_1.4fr_72px_72px] gap-2 border-t px-3 py-2">
                    <span class="text-muted-foreground">{{ $r['d'] }}</span>
                    <span class="truncate">{{ $r['acc'] }}</span>
                    <span class="truncate text-muted-foreground">{{ $r['desc'] }}</span>
                    <span class="font-semibold text-navy">{{ $r['dr'] ? number_format($r['dr']) : '—' }}</span>
                    <span class="font-semibold text-navy">{{ $r['cr'] ? number_format($r['cr']) : '—' }}</span>
                </div>
            @endforeach
            <div class="grid grid-cols-[44px_1.3fr_1.4fr_72px_72px] gap-2 border-t bg-mint/60 px-3 py-2 font-bold text-primary">
                <span></span><span>الإجمالي</span><span>القيود متوازنة ✓</span><span>58,770</span><span>58,770</span>
            </div>
        </div>
    </div>
</div>
