@php
    $nav = ['layout-dashboard', 'book-open', 'file-text', 'shopping-cart', 'receipt', 'bar-chart', 'settings'];
    $lines = [
        ['l' => 'الإيرادات التشغيلية', 'v' => 1284500, 'w' => 100, 'b' => false],
        ['l' => 'تكلفة المبيعات', 'v' => -486200, 'w' => 38, 'b' => false],
        ['l' => 'مجمل الربح', 'v' => 798300, 'w' => 62, 'b' => true],
        ['l' => 'المصروفات الإدارية', 'v' => -255980, 'w' => 20, 'b' => false],
        ['l' => 'صافي الربح', 'v' => 542320, 'w' => 42, 'b' => true],
    ];
@endphp

<div class="flex h-full bg-ivory text-start">
    <aside class="hidden w-14 shrink-0 flex-col items-center gap-3 bg-navy py-4 sm:flex">
        <div class="mb-2 grid size-8 place-items-center rounded-lg bg-primary font-display text-sm font-bold text-primary-foreground">م</div>
        @foreach ($nav as $i => $icon)
            <span @class(['grid size-8 place-items-center rounded-lg text-navy-foreground/50', $i === 5 ? 'bg-navy-foreground/10 text-gold' : null])>
                @include('marketing.partials.icon', ['name' => $icon, 'class' => 'size-4'])
            </span>
        @endforeach
    </aside>
    <div class="min-w-0 flex-1 p-3 sm:p-4">
        @include('marketing.partials.top-bar', ['title' => 'قائمة الدخل · الربع الثالث 2026'])
        <div class="grid gap-2 md:grid-cols-5">
            <div class="rounded-lg border bg-card p-3 md:col-span-3">
                @foreach ($lines as $r)
                    <div @class(['py-1.5', $r['b'] ? 'border-t' : null])>
                        <div class="flex justify-between text-[10px] sm:text-[11px]">
                            <span @class([$r['b'] ? 'font-bold text-navy' : null])>{{ $r['l'] }}</span>
                            <span @class(['font-semibold', $r['v'] < 0 ? 'text-gold' : 'text-navy']) dir="ltr">{{ number_format($r['v']) }}</span>
                        </div>
                        <div class="mt-1 h-1.5 rounded-full bg-muted">
                            <div @class(['h-full rounded-full', $r['v'] < 0 ? 'bg-gold/70' : 'bg-primary']) style="width: {{ $r['w'] }}%"></div>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="flex flex-col items-center justify-center rounded-lg border bg-card p-3 md:col-span-2">
                <svg viewBox="0 0 42 42" class="size-28 -rotate-90" aria-hidden="true">
                    <circle cx="21" cy="21" r="15.9" fill="none" stroke-width="5" class="stroke-muted" />
                    <circle cx="21" cy="21" r="15.9" fill="none" stroke-width="5" stroke-dasharray="42 58" class="stroke-primary" />
                    <circle cx="21" cy="21" r="15.9" fill="none" stroke-width="5" stroke-dasharray="38 62" stroke-dashoffset="-42" class="stroke-gold" />
                </svg>
                <p class="mt-2 text-[11px] font-semibold text-navy">هامش الربح الصافي 42%</p>
            </div>
        </div>
    </div>
</div>
