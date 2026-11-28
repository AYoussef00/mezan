@php
    $light = $light ?? false;
@endphp

<span class="flex items-center gap-2.5">
    <svg viewBox="0 0 40 40" class="size-9 shrink-0" aria-hidden="true">
        <rect width="40" height="40" rx="10" class="fill-navy" />
        <path d="M20 9v20M11 15h18" class="stroke-ivory" stroke-width="2.2" stroke-linecap="round" />
        <path d="M7.5 22a3.5 3.5 0 0 0 7 0L11 15zM25.5 22a3.5 3.5 0 0 0 7 0L29 15z" class="fill-primary" />
        <path d="M15 31h10" class="stroke-gold" stroke-width="2.2" stroke-linecap="round" />
        <circle cx="20" cy="9" r="1.8" class="fill-gold" />
    </svg>
    <span class="flex flex-col leading-none">
        <span class="font-display text-xl font-bold {{ $light ? 'text-navy-foreground' : 'text-navy' }}">ميزان</span>
        <span class="mt-1 text-[10px] font-semibold tracking-[0.3em] text-gold">MIZAN</span>
    </span>
</span>
