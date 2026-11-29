@php
    $sar = fn (int $n) => number_format($n, 0, '.', ',').' ر.س';
    $nav = ['layout-dashboard', 'book-open', 'file-text', 'shopping-cart', 'receipt', 'bar-chart', 'settings'];
    $invoices = [
        ['no' => 'INV-2048', 'c' => 'مؤسسة الأفق التجارية', 'a' => 18450, 's' => 'مدفوعة'],
        ['no' => 'INV-2047', 'c' => 'شركة رواسي للمقاولات', 'a' => 42300, 's' => 'مستحقة'],
        ['no' => 'INV-2046', 'c' => 'مكتب نخبة الخبراء', 'a' => 7800, 's' => 'مدفوعة'],
        ['no' => 'INV-2045', 'c' => 'متاجر الواحة', 'a' => 12950, 's' => 'متأخرة'],
    ];
@endphp

<div class="flex h-full bg-ivory text-start">
    <aside class="hidden w-14 shrink-0 flex-col items-center gap-3 bg-navy py-4 sm:flex">
        <div class="mb-2 grid size-8 place-items-center rounded-lg bg-primary font-display text-sm font-bold text-primary-foreground">م</div>
        @foreach ($nav as $i => $icon)
            <span @class(['grid size-8 place-items-center rounded-lg text-navy-foreground/50', $i === 2 ? 'bg-navy-foreground/10 text-gold' : null])>
                @include('marketing.partials.icon', ['name' => $icon, 'class' => 'size-4'])
            </span>
        @endforeach
    </aside>
    <div class="min-w-0 flex-1 p-3 sm:p-4">
        @include('marketing.partials.top-bar', ['title' => 'تابع فواتيرك وحالة كل مستحق.'])
        <div class="mb-2 grid grid-cols-3 gap-2">
            @foreach ([['l' => 'مدفوعة', 'v' => 284300], ['l' => 'مستحقة', 'v' => 96450], ['l' => 'متأخرة', 'v' => 12950]] as $k)
                <div class="rounded-lg border bg-card p-2.5">
                    @include('marketing.partials.status-pill', ['status' => $k['l']])
                    <p class="mt-1.5 truncate font-display text-xs font-bold text-navy sm:text-sm">{{ $sar($k['v']) }}</p>
                </div>
            @endforeach
        </div>
        <div class="rounded-lg border bg-card text-[10px] sm:text-[11px]">
            @foreach ($invoices as $r)
                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 border-b px-3 py-2.5 last:border-0 sm:grid-cols-[80px_1fr_90px_auto]">
                    <span class="hidden text-muted-foreground sm:block" dir="ltr">{{ $r['no'] }}</span>
                    <span class="truncate font-medium">{{ $r['c'] }}</span>
                    <span class="hidden font-semibold text-navy sm:block">{{ $sar($r['a']) }}</span>
                    @include('marketing.partials.status-pill', ['status' => $r['s']])
                </div>
            @endforeach
        </div>
    </div>
</div>
