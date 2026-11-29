@php
    $sar = fn (int $n) => number_format($n, 0, '.', ',').' ر.س';
    $nav = ['layout-dashboard', 'book-open', 'file-text', 'shopping-cart', 'receipt', 'bar-chart', 'settings'];
    $kpis = [
        ['l' => 'إجمالي الإيرادات', 'v' => 1284500, 'd' => '+12.4%', 'up' => true],
        ['l' => 'المصروفات', 'v' => 742180, 'd' => '+4.1%', 'up' => false],
        ['l' => 'صافي الربح', 'v' => 542320, 'd' => '+18.2%', 'up' => true],
    ];
    $ops = [
        ['t' => 'تحويل من مؤسسة الأفق', 'a' => 18450, 'in' => true],
        ['t' => 'إيجار المستودع', 'a' => 9500, 'in' => false],
        ['t' => 'دفعة من شركة رواسي للمقاولات', 'a' => 21000, 'in' => true],
        ['t' => 'رواتب شهر أغسطس', 'a' => 64200, 'in' => false],
    ];
    $invoices = [
        ['no' => 'INV-2048', 'c' => 'مؤسسة الأفق التجارية', 'a' => 18450, 's' => 'مدفوعة'],
        ['no' => 'INV-2047', 'c' => 'شركة رواسي للمقاولات', 'a' => 42300, 's' => 'مستحقة'],
        ['no' => 'INV-2046', 'c' => 'مكتب نخبة الخبراء', 'a' => 7800, 's' => 'مدفوعة'],
    ];
@endphp

<div class="flex h-full bg-ivory text-start">
    <aside class="hidden w-14 shrink-0 flex-col items-center gap-3 bg-navy py-4 sm:flex">
        <div class="mb-2 grid size-8 place-items-center rounded-lg bg-primary font-display text-sm font-bold text-primary-foreground">م</div>
        @foreach ($nav as $i => $icon)
            <span @class(['grid size-8 place-items-center rounded-lg text-navy-foreground/50', $i === 0 ? 'bg-navy-foreground/10 text-gold' : null])>
                @include('marketing.partials.icon', ['name' => $icon, 'class' => 'size-4'])
            </span>
        @endforeach
    </aside>
    <div class="min-w-0 flex-1 p-3 sm:p-4">
        @include('marketing.partials.top-bar', ['title' => 'هذه نظرة سريعة على أداء منشأتك خلال أغسطس 2026.'])
        <div class="grid grid-cols-3 gap-2">
            @foreach ($kpis as $k)
                <div class="rounded-lg border bg-card p-2.5">
                    <p class="truncate text-[10px] text-muted-foreground">{{ $k['l'] }}</p>
                    <p class="mt-1 truncate font-display text-xs font-bold text-navy sm:text-sm">{{ $sar($k['v']) }}</p>
                    <p @class(['mt-0.5 text-[10px] font-semibold', $k['up'] ? 'text-primary' : 'text-gold']) dir="ltr">{{ $k['d'] }}</p>
                </div>
            @endforeach
        </div>
        <div class="mt-2 grid gap-2 md:grid-cols-5">
            <div class="rounded-lg border bg-card p-3 md:col-span-3">
                <div class="mb-2 flex items-center justify-between">
                    <p class="text-[11px] font-semibold text-navy">التدفقات النقدية</p>
                    <div class="flex gap-2 text-[9px] text-muted-foreground">
                        <span class="flex items-center gap-1"><i class="size-2 rounded-sm bg-primary"></i>النقد الداخل</span>
                        <span class="flex items-center gap-1"><i class="size-2 rounded-sm bg-gold/70"></i>النقد الخارج</span>
                    </div>
                </div>
                <div class="h-28">@include('marketing.partials.cashflow-chart')</div>
            </div>
            <div class="rounded-lg border bg-card p-3 md:col-span-2">
                <p class="mb-2 text-[11px] font-semibold text-navy">آخر العمليات المالية</p>
                @foreach ($ops as $r)
                    <div class="flex items-center justify-between gap-2 border-b border-border/60 py-1.5 last:border-0">
                        <span class="flex min-w-0 items-center gap-1.5">
                            <span @class(['grid size-5 shrink-0 place-items-center rounded-md', $r['in'] ? 'bg-mint text-primary' : 'bg-gold/15 text-gold'])>
                                @include('marketing.partials.icon', ['name' => $r['in'] ? 'arrow-down-left' : 'arrow-up-left', 'class' => 'size-3'])
                            </span>
                            <span class="truncate text-[10px]">{{ $r['t'] }}</span>
                        </span>
                        <span @class(['shrink-0 text-[10px] font-semibold', $r['in'] ? 'text-primary' : 'text-navy'])>{{ $r['in'] ? '+' : '-' }}{{ number_format($r['a']) }}</span>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="mt-2 hidden rounded-lg border bg-card p-3 sm:block">
            <div class="mb-1.5 flex items-center justify-between">
                <p class="text-[11px] font-semibold text-navy">فواتير تحتاج متابعة</p>
                <p class="text-[10px] text-muted-foreground">إجمالي المستحقات القائمة: <b class="text-navy">{{ $sar(55250) }}</b></p>
            </div>
            @foreach ($invoices as $r)
                <div class="grid grid-cols-[70px_1fr_auto_64px] items-center gap-2 py-1 text-[10px]">
                    <span class="text-muted-foreground" dir="ltr">{{ $r['no'] }}</span>
                    <span class="truncate">{{ $r['c'] }}</span>
                    <span class="font-semibold text-navy">{{ $sar($r['a']) }}</span>
                    <span class="text-end">@include('marketing.partials.status-pill', ['status' => $r['s']])</span>
                </div>
            @endforeach
        </div>
    </div>
</div>
