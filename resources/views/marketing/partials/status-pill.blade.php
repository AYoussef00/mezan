@php
    $tone = match ($status) {
        'مدفوعة' => 'bg-mint text-primary',
        'مستحقة' => 'bg-gold/15 text-navy',
        'متأخرة' => 'bg-destructive/10 text-destructive',
        default => 'bg-muted text-muted-foreground',
    };
@endphp

<span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $tone }}">{{ $status }}</span>
