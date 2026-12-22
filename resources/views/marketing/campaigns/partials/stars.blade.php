@php
    $filled = (int) round((float) $score);
@endphp
<span class="inline-flex items-center gap-0.5 text-gold" role="img" aria-label="{{ __('campaigns.rating.stars', ['score' => $score]) }}">
    @for ($i = 1; $i <= 5; $i++)
        <svg viewBox="0 0 24 24" class="size-4 {{ $i <= $filled ? 'fill-current' : 'fill-none opacity-40' }}" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z"/></svg>
    @endfor
</span>
