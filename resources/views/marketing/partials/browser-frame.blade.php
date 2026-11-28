@php
    $url = $url ?? 'app.mizan.sa';
    $liveUrl = $liveUrl ?? false;
@endphp

<div class="overflow-hidden rounded-xl border bg-card shadow-float {{ $class ?? '' }}">
    <div class="flex items-center gap-3 border-b bg-muted/70 px-3 py-2" dir="ltr">
        <div class="flex gap-1.5">
            <i class="size-2.5 rounded-full bg-border"></i>
            <i class="size-2.5 rounded-full bg-border"></i>
            <i class="size-2.5 rounded-full bg-border"></i>
        </div>
        <div class="mx-auto rounded-md bg-card px-6 py-0.5 text-[10px] text-muted-foreground" @if ($liveUrl) data-showcase-url @endif>{{ $url }}</div>
    </div>
    {{ $slot ?? '' }}
</div>
