@props(['title'])

<div class="mb-3 flex items-center justify-between gap-2">
    <div class="min-w-0">
        <p class="text-[10px] text-muted-foreground">صباح الخير، عبدالله</p>
        <p class="truncate font-display text-sm font-semibold text-navy">{{ $title }}</p>
    </div>
    <div class="flex shrink-0 items-center gap-2">
        <span class="hidden items-center gap-1.5 rounded-md border bg-card px-2 py-1 text-[10px] text-muted-foreground md:flex">
            @include('marketing.partials.icon', ['name' => 'search', 'class' => 'size-3'])
            ابحث عن فاتورة أو قيد
        </span>
        <span class="grid size-6 place-items-center rounded-md border bg-card">
            @include('marketing.partials.icon', ['name' => 'bell', 'class' => 'size-3 text-navy'])
        </span>
        <span class="grid size-6 place-items-center rounded-full bg-gold/30 text-[10px] font-bold text-navy">ع</span>
    </div>
</div>
