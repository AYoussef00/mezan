@php
    $tone = match ($status) {
        'paid', 'مدفوعة' => 'bg-mint text-primary',
        'due', 'مستحقة' => 'bg-gold/15 text-navy',
        'overdue', 'متأخرة' => 'bg-destructive/10 text-destructive',
        default => 'bg-muted text-muted-foreground',
    };

    $label = match ($status) {
        'paid', 'مدفوعة' => __('marketing.features.paid'),
        'due', 'مستحقة' => __('marketing.features.due'),
        default => $status,
    };
@endphp

<span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $tone }}">{{ $label }}</span>
