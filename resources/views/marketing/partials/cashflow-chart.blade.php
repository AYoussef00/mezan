@php
    $months = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس'];
    $income = [62, 70, 58, 78, 84, 76, 92, 98];
    $expense = [40, 46, 42, 50, 48, 55, 52, 58];
@endphp

<div class="flex h-full items-stretch gap-2 {{ $class ?? '' }}">
    @foreach ($months as $i => $month)
        <div class="flex flex-1 flex-col items-center gap-1.5">
            <div class="flex min-h-0 w-full flex-1 items-end justify-center gap-[3px]">
                <div class="mezan-chart-bar w-1/2 max-w-3 rounded-t-sm bg-primary" style="height: {{ $income[$i] }}%; animation-delay: {{ $i * 60 }}ms"></div>
                <div class="mezan-chart-bar w-1/2 max-w-3 rounded-t-sm bg-gold/70" style="height: {{ $expense[$i] }}%; animation-delay: {{ $i * 60 + 30 }}ms"></div>
            </div>
            <span class="text-[9px] text-muted-foreground">{{ mb_substr($month, 0, 3) }}</span>
        </div>
    @endforeach
</div>
