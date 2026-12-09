@php
    $up = $up ?? true;
    $d = $up
        ? 'M0 28 L15 22 L30 25 L45 15 L60 18 L75 8 L90 10 L100 2'
        : 'M0 6 L15 10 L30 8 L45 16 L60 13 L75 20 L90 18 L100 26';
@endphp

<svg viewBox="0 0 100 30" class="mezan-sparkline h-8 w-full {{ $class ?? '' }}" preserveAspectRatio="none" aria-hidden="true">
    <path d="{{ $d }}" fill="none" stroke-width="2" class="{{ $up ? 'stroke-primary' : 'stroke-gold' }}" vector-effect="non-scaling-stroke" />
</svg>
